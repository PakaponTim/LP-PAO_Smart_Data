param(
    [switch]$NoPause
)

$Host.UI.RawUI.WindowTitle = 'LP-PAO Smart Data - Start All 3 Services'
$Root = 'D:\LP-PAO_Smart_Data'
Set-Location $Root

Write-Host '========================================================================' -ForegroundColor Cyan
Write-Host '  LP-PAO Smart Data - Starting All 3 Services' -ForegroundColor Green
Write-Host '  1) PHP Web Server (http://127.0.0.1:7000)'
Write-Host '  2) Smart Sleep Scheduler (php_server\scheduler.php)'
Write-Host '  3) Cloudflare Quick Tunnel (HTTPS for Mobile & GPS)'
Write-Host '========================================================================' -ForegroundColor Cyan
Write-Host ''

# 1. Locate PHP
$PhpBin = @('C:\laragon\bin\php\php-7.2.19-Win32-VC15-x64\php.exe', 'C:\xampp\php\php.exe') | Where-Object { Test-Path $_ } | Select-Object -First 1
if (-not $PhpBin) {
    $cmdPhp = Get-Command php.exe -ErrorAction SilentlyContinue
    if ($cmdPhp) { $PhpBin = $cmdPhp.Source }
}
if (-not $PhpBin -or -not (Test-Path $PhpBin)) {
    Write-Host '[ERROR] php.exe not found. Please check Laragon or PHP installation.' -ForegroundColor Red
    if (-not $NoPause) { Read-Host 'Press Enter to close' }
    exit 1
}

# 2. Locate Cloudflared
$CfBin = @('C:\Program Files (x86)\cloudflared\cloudflared.exe', 'C:\Program Files\cloudflared\cloudflared.exe') | Where-Object { Test-Path $_ } | Select-Object -First 1
if (-not $CfBin) {
    $cmdCf = Get-Command cloudflared.exe -ErrorAction SilentlyContinue
    if ($cmdCf) { $CfBin = $cmdCf.Source }
}

# 3. Stop any existing instances first so port 7000 is clean
$oldProcs = Get-CimInstance Win32_Process | Where-Object {
    ($_.Name -match '^php(\.exe)?$' -and $_.CommandLine -match 'router\.php|scheduler\.php|127\.0\.0\.1:7000') -or
    ($_.Name -match '^cloudflared(\.exe)?$' -and $_.CommandLine -match '7000')
}
foreach ($p in $oldProcs) {
    & taskkill.exe /F /T /PID $p.ProcessId 2>$null | Out-Null
}
Start-Sleep -Milliseconds 700

$RuntimeDir = Join-Path $Root 'runtime'
if (-not (Test-Path $RuntimeDir)) { New-Item -ItemType Directory -Path $RuntimeDir -Force | Out-Null }
$PhpLog  = Join-Path $RuntimeDir 'php_server.log'
$PhpErr  = Join-Path $RuntimeDir 'php_server_err.log'
$SchLog  = Join-Path $RuntimeDir 'scheduler.log'
$SchErr  = Join-Path $RuntimeDir 'scheduler_err.log'
$CfLog   = Join-Path $RuntimeDir 'cloudflared_tunnel.log'
$CfErr   = Join-Path $RuntimeDir 'cloudflared_tunnel_err.log'
$PidFile = Join-Path $RuntimeDir 'service_pids.json'
Remove-Item -Force -ErrorAction SilentlyContinue $CfLog, $CfErr, $PidFile

# 4. Start Service 1: PHP Web Server (Port 7000) - Hidden background
Write-Host '[1/3] Starting PHP Web Server (127.0.0.1:7000)...' -ForegroundColor Yellow
$p1 = Start-Process -FilePath $PhpBin -ArgumentList @('-S', '127.0.0.1:7000', 'php_server\router.php') -WorkingDirectory $Root -RedirectStandardOutput $PhpLog -RedirectStandardError $PhpErr -WindowStyle Hidden -PassThru

# 5. Start Service 2: Smart Sleep Scheduler - Hidden background
Write-Host '[2/3] Starting Smart Sleep Scheduler (php_server\scheduler.php)...' -ForegroundColor Yellow
$p2 = Start-Process -FilePath $PhpBin -ArgumentList @('php_server\scheduler.php') -WorkingDirectory $Root -RedirectStandardOutput $SchLog -RedirectStandardError $SchErr -WindowStyle Hidden -PassThru

# 6. Start Service 3: Cloudflare Quick Tunnel - Hidden background
$p3 = $null
if ($CfBin -and (Test-Path $CfBin)) {
    Write-Host '[3/3] Starting Cloudflare Quick Tunnel (HTTPS)...' -ForegroundColor Yellow
    $p3 = Start-Process -FilePath $CfBin -ArgumentList @('tunnel', '--url', 'http://127.0.0.1:7000') -WorkingDirectory $Root -RedirectStandardOutput $CfLog -RedirectStandardError $CfErr -WindowStyle Hidden -PassThru
} else {
    Write-Host '[WARN] cloudflared.exe not found - started PHP Server & Scheduler only.' -ForegroundColor DarkYellow
}

# Save PIDs for clean shutdown
$pidMap = @{ phpServer = $p1.Id; scheduler = $p2.Id; cloudflared = $(if ($p3) { $p3.Id } else { $null }) }
$pidMap | ConvertTo-Json | Set-Content -Path $PidFile -Encoding UTF8

# Wait for Cloudflare Tunnel HTTPS URL
Write-Host ''
Write-Host 'Waiting for Cloudflare Tunnel HTTPS URL (approx. 5-10 seconds)...' -ForegroundColor Gray
$TunnelUrl = $null
for ($i = 0; $i -lt 18; $i++) {
    Start-Sleep -Seconds 1
    foreach ($lf in @($CfErr, $CfLog)) {
        if (Test-Path $lf) {
            $m = Select-String -Path $lf -Pattern 'https://[a-z0-9\-]+\.trycloudflare\.com' -ErrorAction SilentlyContinue | Select-Object -First 1
            if ($m) {
                $TunnelUrl = $m.Matches[0].Value
                break
            }
        }
    }
    if ($TunnelUrl) { break }
}

# Verify local health
$HealthOk = $false
try {
    $h = Invoke-RestMethod -Uri 'http://127.0.0.1:7000/api/health' -TimeoutSec 5
    $HealthOk = ($h.database.connected -eq $true)
} catch { }

Write-Host ''
Write-Host '========================================================================' -ForegroundColor Green
Write-Host '  LP-PAO Smart Data - ALL 3 SERVICES STARTED SUCCESSFULLY!' -ForegroundColor Green
Write-Host '========================================================================' -ForegroundColor Green
Write-Host ("  - PHP Web Server    (PID {0}): http://127.0.0.1:7000  [MySQL={1}]" -f $p1.Id, $(if ($HealthOk) { 'Connected' } else { 'Starting' }))
Write-Host ("  - Smart Scheduler   (PID {0}): Running (Background)" -f $p2.Id)
if ($p3) {
    Write-Host ("  - Cloudflare Tunnel (PID {0}): Running (Background)" -f $p3.Id)
}
Write-Host ''
Write-Host '  Local URLs:' -ForegroundColor Cyan
Write-Host '    - Public Dashboard:  http://127.0.0.1:7000/public.html'
Write-Host '    - Admin Back-Office: http://127.0.0.1:7000/index.html'
Write-Host '    - Mobile GIS:        http://127.0.0.1:7000/mobile.html'
Write-Host ''
if ($TunnelUrl) {
    Write-Host '  HTTPS Cloudflare Tunnel (Mobile & GPS Ready):' -ForegroundColor Cyan
    Write-Host ("    - Public Dashboard:  {0}/public.html" -f $TunnelUrl) -ForegroundColor White
    Write-Host ("    - Admin Back-Office: {0}/index.html" -f $TunnelUrl) -ForegroundColor White
    Write-Host ("    - Mobile GIS:        {0}/mobile.html" -f $TunnelUrl) -ForegroundColor White
    Write-Host ''
    try {
        Set-Clipboard -Value ("{0}/public.html" -f $TunnelUrl)
        Write-Host '  [Copied HTTPS Public Dashboard URL to Clipboard]' -ForegroundColor Green
    } catch { }
} else {
    Write-Host '  [NOTE] Cloudflare Tunnel URL not ready yet. Check runtime\cloudflared_tunnel_err.log' -ForegroundColor Yellow
}
Write-Host '========================================================================' -ForegroundColor Green
Write-Host '  You can safely close this window; all 3 services run in the background.'
Write-Host '  To stop all services, double-click the Stop shortcut.'
Write-Host ''
if (-not $NoPause) {
    Read-Host 'Press Enter to close this window'
}
