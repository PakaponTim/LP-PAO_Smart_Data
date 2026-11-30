# =========================================================================
# LP-PAO Smart Data — One-Click Zero-Collision Auto-Deploy to Production
# Replaces manual FileZilla dragging!
#   - Prompts securely for SSH password (never saved to disk)
#   - Builds & PHP-lints the package (or deploys a specific Rollback ZIP)
#   - Uploads via SCP to serrmt.lp-pao.go.th:2222
#   - Extracts ONLY app code (NEVER touches runtime/, db_config.json, accounts, or service1_db)
#   - Runs PHP 8.3 syntax check on Server & verifies live HTTPS /api/health
# =========================================================================

param(
    [string]$RollbackZip = ""
)

$ErrorActionPreference = "Stop"
$root     = "d:\LP-PAO_Smart_Data"
$sshHost  = "serrmt.lp-pao.go.th"
$sshPort  = "2222"
$sshUser  = "service1"
$prodUrl  = "https://service.lp-pao.go.th/service1"

Write-Host "========================================================================" -ForegroundColor Cyan
Write-Host "  LP-PAO Smart Data — Auto-Deploy to Production ($prodUrl)" -ForegroundColor Green
Write-Host "========================================================================" -ForegroundColor Cyan

if ($RollbackZip -ne "") {
    if (-not (Test-Path $RollbackZip)) {
        Write-Host "[ERROR] Rollback ZIP not found: $RollbackZip" -ForegroundColor Red
        exit 1
    }
    $zipToUpload = (Resolve-Path $RollbackZip).Path
    Write-Host "`n[ROLLBACK MODE] Using snapshot: $zipToUpload" -ForegroundColor Yellow
} else {
    & powershell -ExecutionPolicy Bypass -File (Join-Path $root "scripts\build_prod_release.ps1")
    if ($LASTEXITCODE -ne 0) { exit 1 }
    $zipToUpload = Join-Path $root "deploy_server\LP-PAO_Smart_Data_Server_Deploy.zip"
}

# Prompt securely for SSH password (zero plaintext stored in script)
$secPass = Read-Host "กรอกรหัสผ่าน SSH สำหรับ $sshUser@$sshHost (Port $sshPort)" -AsSecureString
$bstr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secPass)
$plainPass = [Runtime.InteropServices.Marshal]::PtrToStringAuto($bstr)
[Runtime.InteropServices.Marshal]::ZeroFreeBSTR($bstr)

if ([string]::IsNullOrWhiteSpace($plainPass)) {
    Write-Host "[ABORTED] ไม่ได้กรอกรหัสผ่าน ยกเลิกการอัปโหลด" -ForegroundColor Red
    exit 1
}

$askPassCmd = Join-Path $env:TEMP ("lppao_askpass_" + [guid]::NewGuid().ToString("N") + ".cmd")
"@echo off`r`necho %LPPAO_SSH_PASS%`r`n" | Set-Content -Path $askPassCmd -Encoding ASCII

try {
    $env:LPPAO_SSH_PASS = $plainPass
    $env:SSH_ASKPASS = $askPassCmd
    $env:SSH_ASKPASS_REQUIRE = "force"
    $env:DISPLAY = "none"

    Write-Host "`n[Deploy 1/3] Uploading $(Split-Path $zipToUpload -Leaf) to $sshHost ..." -ForegroundColor Cyan
    & scp.exe -o StrictHostKeyChecking=accept-new -P $sshPort $zipToUpload "${sshUser}@${sshHost}:/home/service1/tmp/auto_deploy.zip"
    if ($LASTEXITCODE -ne 0) { throw "SCP upload failed." }

    Write-Host "[Deploy 2/3] Extracting code safely on Server (preserving runtime/ & cloud_snapshots/) ..." -ForegroundColor Cyan
    $remoteSh = (@'
set -e
php -r '
$zipPath = "/home/service1/tmp/auto_deploy.zip";
$dest = "/home/service1/public_html";
$zip = new ZipArchive();
if ($zip->open($zipPath) !== true) { fwrite(STDERR, "Failed to open deploy zip\n"); exit(1); }
$updated = 0;
for ($i = 0; $i < $zip->numFiles; $i++) {
    $name = $zip->getNameIndex($i);
    if (substr($name, -1) === "/") continue;
    $rel = preg_replace("#^LP-PAO_Smart_Data/#", "", $name);
    if ($rel === "" || strpos($rel, "..") !== false) continue;
    // Strict Zero-Collision guard: never overwrite runtime/ or cloud_snapshots/ live files
    if (strpos($rel, "runtime/") === 0 || strpos($rel, "cloud_snapshots/") === 0) continue;
    if (in_array($rel, [".env", "config.json", "domain_config.json"], true)) continue;
    $target = $dest . "/" . $rel;
    $dir = dirname($target);
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    file_put_contents($target, $zip->getFromIndex($i));
    $updated++;
}
$zip->close();
@unlink($zipPath);
echo "  Updated {$updated} code files cleanly (runtime/ untouched).\n";
'
chmod 700 /home/service1/public_html/runtime /home/service1/public_html/runtime/php_7000 /home/service1/public_html/runtime/security /home/service1/public_html/cloud_snapshots
for f in $(find /home/service1/public_html -maxdepth 2 -name "*.php"); do
    php -l "$f" >/dev/null
done
echo "  Server PHP 8.3 syntax verification: PASS"
'@) -replace "`r", ""

    $remoteSh | & ssh.exe -o StrictHostKeyChecking=accept-new -p $sshPort "${sshUser}@${sshHost}" "bash -s"
    if ($LASTEXITCODE -ne 0) { throw "Remote extraction/verification failed." }

    Write-Host "[Deploy 3/3] Running live HTTPS smoke test on $prodUrl ..." -ForegroundColor Cyan
    $h = Invoke-RestMethod -Uri "$prodUrl/endpoint.php?r=/api/health" -TimeoutSec 15
    if ($h.database.connected -eq $true) {
        Write-Host "`n✅ DEPLOY SUCCESSFUL 100%!" -ForegroundColor Green
        Write-Host "   Public Portal : $prodUrl/" -ForegroundColor White
        Write-Host "   Admin Login   : $prodUrl/login.html" -ForegroundColor White
        Write-Host "   DB Connected  : $($h.database.connected) (Latency: $($h.database.latencyMs) ms | Latest Water: $($h.latestData.waterRecordedAt))`n" -ForegroundColor Gray
    } else {
        Write-Host "`n[WARN] Deployed, but /api/health reported DB not connected. Check $prodUrl/endpoint.php?r=/api/health" -ForegroundColor Yellow
    }
} finally {
    $env:LPPAO_SSH_PASS = $null
    $plainPass = $null
    Remove-Item $askPassCmd -Force -ErrorAction SilentlyContinue
}
