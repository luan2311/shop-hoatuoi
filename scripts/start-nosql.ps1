param(
    [switch] $Seed,
    [switch] $Academic,
    [ValidatePattern('^flower-nosql(?:-[a-z0-9]+)*$')][string] $ProjectName = 'flower-nosql',
    [string] $ComposeOverride,
    [ValidateRange(1024,65535)][int] $MongoPort = 27018,
    [ValidateRange(1024,65535)][int] $RedisPort = 6389,
    [ValidateRange(1024,65535)][int] $BridgePort = 8789,
    [ValidateRange(1024,65535)][int] $MailPort = 1025
)
$ErrorActionPreference = 'Stop'
Set-Location (Split-Path $PSScriptRoot -Parent)
if (-not (Test-Path .env.nosql.local)) {
    @(
        "NOSQL_REDIS_PASSWORD=$([Guid]::NewGuid().ToString('N'))"
        "NOSQL_NEO4J_PASSWORD=$([Guid]::NewGuid().ToString('N'))"
        "NOSQL_BRIDGE_TOKEN=$([Guid]::NewGuid().ToString('N'))"
    ) | Set-Content .env.nosql.local -Encoding ascii
}
if (-not (Test-Path .env)) {
    Copy-Item .env.example .env
}
if ($Academic) {
    foreach ($name in 'NOSQL_CASSANDRA_ADMIN_PASSWORD', 'NOSQL_CASSANDRA_APP_PASSWORD') {
        if (-not (Select-String -Quiet -LiteralPath .env.nosql.local -Pattern "^$name=")) {
            $value = [Convert]::ToHexString([Security.Cryptography.RandomNumberGenerator]::GetBytes(24)).ToLowerInvariant()
            Add-Content -LiteralPath .env.nosql.local -Value "$name=$value" -Encoding ascii
        }
    }
}
foreach ($setting in Get-Content .env.nosql.local | ConvertFrom-StringData | ForEach-Object { $_.GetEnumerator() }) {
    [Environment]::SetEnvironmentVariable($setting.Key, $setting.Value, 'Process')
}
$env:MONGODB_URI = "mongodb://127.0.0.1:$MongoPort/?directConnection=true&replicaSet=tienRS&serverSelectionTimeoutMS=2000"
$env:NOSQL_REDIS_PORT = [string] $RedisPort
$env:NOSQL_BRIDGE_URL = "http://127.0.0.1:$BridgePort"
$env:MONGODB_DATABASE = if ($Academic) { 'shop_hoatuoi_nosql_academic' } else { 'shop_hoatuoi_nosql_demo' }
$env:NOSQL_REDIS_PREFIX = if ($Academic) { 'flower:academic:' } else { 'flower:' }
$env:NOSQL_COMPOSE_PROJECT = $ProjectName
$env:NOSQL_ENABLED = 'true'
if ($Academic) {
    $env:NOSQL_STRICT_SRS = 'true'
    $env:SESSION_DRIVER = 'redis'
    $env:SESSION_CONNECTION = 'flower'
    $env:MAIL_MAILER = 'smtp'
    $env:MAIL_HOST = '127.0.0.1'
    $env:MAIL_PORT = [string] $MailPort
    $env:MAIL_FROM_ADDRESS = 'shop@example.test'
    $env:APP_DEBUG = 'false'
}
$env:XDEBUG_MODE = 'off'
if (Test-Path vendor-runtime/mongodb.ini) {
    $env:PHP_INI_SCAN_DIR = (Resolve-Path vendor-runtime).Path
}
function Assert-LastExit {
    if ($LASTEXITCODE -ne 0) { throw "Command failed with exit code $LASTEXITCODE." }
}
$profiles = if ($Academic) { @('-f','compose.nosql.academic.yml','--profile','academic') } else { @() }
if ($ComposeOverride) { $profiles += @('-f', (Resolve-Path -LiteralPath $ComposeOverride).Path) }
docker compose --project-name $ProjectName --env-file .env.nosql.local -f compose.nosql.yml @profiles up --build -d --wait
Assert-LastExit
if (-not (Select-String -Quiet -Path .env -Pattern '^APP_KEY=.+')) {
    php artisan key:generate
    Assert-LastExit
}
php artisan migrate --path=database/migrations/mongodb --force
Assert-LastExit
if ($Seed -and $Academic) {
    $academicDatabase = $env:MONGODB_DATABASE
    try {
        $env:MONGODB_DATABASE = 'shop_hoatuoi_nosql_demo'
        php artisan flowers:import-samples --target=shop_hoatuoi_nosql_demo --apply --no-interaction
        Assert-LastExit
    } finally {
        $env:MONGODB_DATABASE = $academicDatabase
    }
    php artisan nosql:seed-academic
    Assert-LastExit
} elseif ($Seed) {
    php artisan flowers:import-samples --target=shop_hoatuoi_nosql_demo --apply
    Assert-LastExit
    php artisan db:seed --class=SalesDemoSeeder --force
    Assert-LastExit
}
php artisan nosql:health
Assert-LastExit
php artisan nosql:reconcile --backfill
Assert-LastExit
if ($Academic) {
    php artisan nosql:sync --limit=1000
    Assert-LastExit
}
Write-Output "This shell now targets $env:MONGODB_DATABASE on project $ProjectName."
