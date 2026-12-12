#Requires -Version 7.4
param([string] $ProjectName = 'flower-handoff-member')
. "$PSScriptRoot/Common.ps1"
$profile = Get-HandoffProfile $ProjectName
$stateFile = Join-Path $profile.directory 'demo-processes.json'
if (Test-Path -LiteralPath $stateFile) {
    $state = Get-Content -Raw -LiteralPath $stateFile | ConvertFrom-Json
    foreach ($entry in $state) {
        $process = Get-Process -Id $entry.id -ErrorAction SilentlyContinue
        if ($process -and $process.ProcessName -eq $entry.name -and $process.StartTime.ToFileTimeUtc() -eq $entry.started) {
            & taskkill.exe /PID $process.Id /T /F | Out-Null
        }
    }
}
Invoke-HandoffCompose $profile @('stop')
