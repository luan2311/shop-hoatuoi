#Requires -Version 7.4
param([string] $ProjectName = 'flower-handoff-member')
. "$PSScriptRoot/Common.ps1"
Set-Location $HandoffRoot
$profile = Get-HandoffProfile $ProjectName
Set-HandoffEnvironment $profile
if (!(Test-Path -LiteralPath (Join-Path $profile.directory 'import.json'))) { throw 'Complete SETUP.ps1 first.' }
$lock = [IO.File]::Open((Join-Path $profile.directory 'demo.lock'),'OpenOrCreate','ReadWrite','None')
$stateFile = Join-Path $profile.directory 'demo-processes.json'
$started = @()
try {
    Invoke-HandoffCompose $profile @('up','-d','--wait','--wait-timeout','240')
    Invoke-Checked php @('artisan','stack:status','--no-interaction')
    $occupied = @(Get-NetTCPConnection -State Listen -ErrorAction SilentlyContinue |
        Where-Object LocalPort -In ($profile.http..($profile.http+3)))
    if ($occupied.Count) { throw 'An HTTP or SSE port for this profile is already in use.' }
    $server = Start-Process -FilePath (Get-Command node).Source -ArgumentList 'scripts/nosql-demo-server.cjs' -WorkingDirectory $HandoffRoot -WindowStyle Hidden -PassThru
    $started += $server
    $scheduler = Start-Process -FilePath (Get-Command php).Source -ArgumentList 'artisan','schedule:work','--no-interaction' -WorkingDirectory $HandoffRoot -WindowStyle Hidden -PassThru
    $started += $scheduler
    $state = @($started | ForEach-Object { @{id=$_.Id; started=$_.StartTime.ToFileTimeUtc(); name=$_.ProcessName} })
    ConvertTo-Json -InputObject $state | Set-Content -LiteralPath $stateFile -Encoding utf8
    $ready = $false
    for ($i=0; $i -lt 30; $i++) {
        if ($server.HasExited -or $scheduler.HasExited) { throw 'A demo process exited during startup.' }
        try {
            $status = (Invoke-WebRequest -Uri $env:APP_URL -TimeoutSec 2 -SkipHttpErrorCheck -NoProxy).StatusCode
            if ($status -eq 200) { $ready = $true; break }
        } catch {
            Start-Sleep -Milliseconds 500
        }
    }
    if (!$ready) { throw 'The homepage did not become ready.' }
    & "$PSScriptRoot/HEALTH_CHECK.ps1" -ProjectName $ProjectName
    Write-Host "Website $env:APP_URL/ | Admin $env:APP_URL/admin/nosql"
    $server.WaitForExit()
    if ($server.ExitCode -ne 0) { throw "Demo HTTP server exited with status $($server.ExitCode)." }
} finally {
    foreach ($process in $started) {
        if (!$process.HasExited) { & taskkill.exe /PID $process.Id /T /F | Out-Null }
    }
    if (Test-Path -LiteralPath $stateFile) { Remove-Item -LiteralPath $stateFile }
    $lock.Dispose()
}
