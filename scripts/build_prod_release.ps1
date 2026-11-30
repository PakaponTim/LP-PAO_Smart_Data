# =========================================================================
# LP-PAO Smart Data — One-Click Dev -> Production Zero-Collision Release Builder
# Run this script after finishing new features on your Dev PC:
#   powershell -ExecutionPolicy Bypass -File d:\LP-PAO_Smart_Data\scripts\build_prod_release.ps1
# =========================================================================

$ErrorActionPreference = "Stop"
$root = "d:\LP-PAO_Smart_Data"
$php  = "C:\laragon\bin\php\php-7.2.19-Win32-VC15-x64\php.exe"

Write-Host "`n[1/4] Syncing root frontend files -> backend_ui/ ..." -ForegroundColor Cyan
$syncFiles = @(
    "index.html", "public.html", "mobile.html", "login.html", "control.html",
    "notification.html", "operations.html", "accounts.html", "setup.html",
    "guide.html", "emergency_cloud.html", "db_compare.html",
    "auth-client.js", "socketio_client.js", "setup.js", "accounts.js", "operations.js"
)
foreach ($f in $syncFiles) {
    $src = Join-Path $root $f
    $dst = Join-Path (Join-Path $root "backend_ui") $f
    if (Test-Path $src) { Copy-Item $src $dst -Force }
}
foreach ($sub in @("js", "css")) {
    $srcDir = Join-Path $root $sub
    $dstDir = Join-Path (Join-Path $root "backend_ui") $sub
    if (Test-Path $srcDir) {
        if (-not (Test-Path $dstDir)) { New-Item -ItemType Directory -Path $dstDir | Out-Null }
        Copy-Item (Join-Path $srcDir "*") $dstDir -Force
    }
}
Write-Host "  Synced frontend files cleanly." -ForegroundColor Green

Write-Host "`n[2/4] Checking PHP 7.2 syntax across all PHP files ..." -ForegroundColor Cyan
$phpFiles = @(Get-ChildItem (Join-Path $root "*.php") -File) + @(Get-ChildItem (Join-Path $root "php_server\*.php") -File)
foreach ($pf in $phpFiles) {
    $out = & $php -l $pf.FullName 2>&1
    if ($LASTEXITCODE -ne 0) {
        Write-Host "  SYNTAX ERROR in $($pf.Name): $out" -ForegroundColor Red
        exit 1
    }
}
Write-Host "  Passed PHP 7.2 syntax check ($($phpFiles.Count)/$($phpFiles.Count) files)." -ForegroundColor Green

Write-Host "`n[3/4] Building Zero-Collision ZIP + Safe SQL files ..." -ForegroundColor Cyan
& $php (Join-Path $root "php_server\build_server_package.php")
if ($LASTEXITCODE -ne 0) { exit 1 }

Write-Host "`n[4/4] Computing SHA-256 & saving rollback snapshot ..." -ForegroundColor Cyan
$zipPath = Join-Path $root "deploy_server\LP-PAO_Smart_Data_Server_Deploy.zip"
$histDir = Join-Path $root "deploy_server\releases_history"
if (-not (Test-Path $histDir)) { New-Item -ItemType Directory -Path $histDir | Out-Null }
$stamp = Get-Date -Format "yyyyMMdd_HHmmss"
$snapZip = Join-Path $histDir "release_$stamp.zip"
Copy-Item $zipPath $snapZip -Force
# Keep latest 5 release snapshots automatically for instant rollback
Get-ChildItem $histDir -Filter "release_*.zip" | Sort-Object LastWriteTime -Descending | Select-Object -Skip 5 | Remove-Item -Force -ErrorAction SilentlyContinue

$hash = (Get-FileHash $zipPath -Algorithm SHA256).Hash
$sizeMb = [Math]::Round((Get-Item $zipPath).Length / 1MB, 2)
Write-Host "  READY FOR UPLOAD : $zipPath ($sizeMb MB)" -ForegroundColor Green
Write-Host "  ROLLBACK SNAPSHOT: $snapZip (kept latest 5)" -ForegroundColor Cyan
Write-Host "  SHA-256          : $hash" -ForegroundColor Gray
Write-Host "  Safe to overwrite Production folder (db_config.json / config.json / domain_config.json / accounts / service1_db are NEVER touched!).`n" -ForegroundColor Yellow
