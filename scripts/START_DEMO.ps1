param(
    [switch] $Seed,
    [ValidatePattern('^flower-nosql(?:-[a-z0-9]+)*$')][string] $ProjectName='flower-nosql',
    [string] $ComposeOverride,
    [ValidateRange(1024,65535)][int] $MongoPort=27018,
    [ValidateRange(1024,65535)][int] $RedisPort=6389,
    [ValidateRange(1024,65535)][int] $BridgePort=8789,
    [ValidateRange(1024,65535)][int] $MailPort=1025,
    [ValidateRange(1024,65530)][int] $HttpPort=8092
)
$ErrorActionPreference='Stop'
Set-Location (Split-Path $PSScriptRoot -Parent)
if ($Seed -and !$env:NOSQL_ACADEMIC_PASSWORD) {
    throw 'Set NOSQL_ACADEMIC_PASSWORD in this session before seeding.'
}
if (!(Test-Path vendor/autoload.php) -or !(Test-Path public/build/manifest.json)) {
    throw 'Install Composer dependencies, run npm ci and build before starting.'
}
$env:NOSQL_HTTP_PORT=[string]$HttpPort
$env:NOSQL_HTTP_WORKER_BASE=[string]($HttpPort+1)
$env:NOSQL_HTTP_WORKERS='2'
$env:NOSQL_HTTP_QUIET='1'
$env:APP_URL="http://127.0.0.1:$HttpPort"
. "$PSScriptRoot/start-nosql.ps1" -Academic -Seed:$Seed -ProjectName $ProjectName -ComposeOverride $ComposeOverride -MongoPort $MongoPort -RedisPort $RedisPort -BridgePort $BridgePort -MailPort $MailPort
php artisan storage:link --no-interaction
if ($LASTEXITCODE -ne 0) { throw 'Storage link failed.' }
php artisan stack:status --no-interaction
if ($LASTEXITCODE -ne 0) { throw 'At least one database is unavailable.' }
$logDir=(New-Item vendor-runtime/demo -ItemType Directory -Force).FullName
$php=(Get-Command php -CommandType Application).Source
$scheduler=Start-Process -FilePath $php -ArgumentList 'artisan','schedule:work','--no-interaction' -WindowStyle Hidden -PassThru -RedirectStandardOutput (Join-Path $logDir "$ProjectName-scheduler.log") -RedirectStandardError (Join-Path $logDir "$ProjectName-scheduler.err")
try {
    Write-Host "Demo $env:APP_URL. Press Ctrl+C to close the website and scheduler."
    node "$PSScriptRoot/nosql-demo-server.cjs"
    if ($LASTEXITCODE -ne 0) { throw 'Demo HTTP process exited with an error.' }
} finally {
    if (!$scheduler.HasExited) { Stop-Process -Id $scheduler.Id }
}
