#Requires -Version 7.4
param([string] $ProjectName = 'flower-handoff-member')
. "$PSScriptRoot/Common.ps1"
Set-Location $HandoffRoot
$profile = Get-HandoffProfile $ProjectName
Set-HandoffEnvironment $profile
function Assert-HttpStatus([string] $Url, [int[]] $Expected) {
    $status = Invoke-Checked curl.exe @('--noproxy','*','-s','-o','NUL','-w','%{http_code}','--max-time','8',$Url)
    if ([int]$status -notin $Expected) { throw "Unexpected HTTP $status at $Url." }
    Write-Host "$status $Url"
}
Invoke-Checked php @('artisan','stack:status','--no-interaction')
Assert-HttpStatus "$env:APP_URL/" @(200)
Assert-HttpStatus "$env:APP_URL/admin/nosql" @(302,303)
Assert-HttpStatus "http://127.0.0.1:$($profile.mailHttp)/" @(200)
$state = Get-Content -Raw -LiteralPath (Join-Path $profile.directory 'demo-processes.json') | ConvertFrom-Json
$scheduler = $state | Where-Object name -EQ 'php' | Select-Object -First 1
if (!$scheduler) { throw 'Scheduler is absent from the demo process record.' }
$process = Get-Process -Id $scheduler.id -ErrorAction SilentlyContinue
if (!$process -or $process.StartTime.ToFileTimeUtc() -ne $scheduler.started) { throw 'Scheduler process is not running.' }
$outbox = Invoke-HandoffMongo $profile 'print(JSON.stringify({pending:db.nosql_outbox.countDocuments({pending:true}),failed:db.nosql_outbox.countDocuments({state:"failed"})}));' | ConvertFrom-Json
if ($outbox.pending -or $outbox.failed) { throw "Outbox pending=$($outbox.pending) failed=$($outbox.failed)." }
Write-Host 'Scheduler running; outbox pending=0, failed=0.'
