param(
    [switch]$NoPause
)

$Host.UI.RawUI.WindowTitle = 'LP-PAO Smart Data - Stop All 3 Services'

Write-Host '========================================================================' -ForegroundColor Yellow
Write-Host '  LP-PAO Smart Data - Stopping All 3 Services' -ForegroundColor Yellow
Write-Host '========================================================================' -ForegroundColor Yellow

$PidFile = 'D:\LP-PAO_Smart_Data\runtime\service_pids.json'
$killedIds = New-Object System.Collections.Generic.HashSet[int]

if (Test-Path $PidFile) {
    try {
        $pm = Get-Content -Path $PidFile -Raw | ConvertFrom-Json
        foreach ($prop in @('phpServer', 'scheduler', 'cloudflared')) {
            $idVal = $pm.$prop
            if ($idVal -and [int]$idVal -gt 0) {
                $pr = Get-Process -Id ([int]$idVal) -ErrorAction SilentlyContinue
                if ($pr) {
                    Write-Host ("  [STOP] {0} (PID {1})" -f $pr.ProcessName, $pr.Id) -ForegroundColor Red
                    & taskkill.exe /F /T /PID $pr.Id 2>$null | Out-Null
                    [void]$killedIds.Add($pr.Id)
                }
            }
        }
    } catch { }
    Remove-Item -Force -ErrorAction SilentlyContinue $PidFile
}

$procs = Get-CimInstance Win32_Process | Where-Object {
    ($_.Name -match '^php(\.exe)?$' -and $_.CommandLine -match 'router\.php|scheduler\.php|127\.0\.0\.1:7000') -or
    ($_.Name -match '^cloudflared(\.exe)?$' -and $_.CommandLine -match '7000')
}

if ($procs) {
    foreach ($p in $procs) {
        if (-not $killedIds.Contains([int]$p.ProcessId)) {
            Write-Host ("  [STOP] {0} (PID {1})" -f $p.Name, $p.ProcessId) -ForegroundColor Red
            & taskkill.exe /F /T /PID $p.ProcessId 2>$null | Out-Null
            [void]$killedIds.Add([int]$p.ProcessId)
        }
    }
}

$stopped = $killedIds.Count
if ($stopped -eq 0) {
    Write-Host '  No running LP-PAO Smart Data services found.' -ForegroundColor Gray
}

Start-Sleep -Milliseconds 500
$portOpen = [bool](Get-NetTCPConnection -LocalPort 7000 -State Listen -ErrorAction SilentlyContinue)
Write-Host ''
Write-Host ("  All services stopped cleanly (Stopped: {0} | Port 7000 Listening: {1})" -f $stopped, $portOpen) -ForegroundColor Green
Write-Host '========================================================================' -ForegroundColor Yellow
if (-not $NoPause) {
    Start-Sleep -Seconds 2
}
