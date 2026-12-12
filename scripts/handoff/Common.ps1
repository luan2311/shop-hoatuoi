$ErrorActionPreference = 'Stop'
$script:HandoffRoot = (Resolve-Path (Join-Path $PSScriptRoot '../..')).Path
$script:HandoffData = Join-Path $HandoffRoot 'database/handoff'
$script:AcademicDb = 'shop_hoatuoi_nosql_academic'

function Invoke-Checked([string] $Executable, [string[]] $Arguments) {
    & $Executable @Arguments
    if ($LASTEXITCODE -ne 0) {
        throw "$Executable exited with status $LASTEXITCODE."
    }
}

function New-HandoffSecret {
    [Convert]::ToHexString([Security.Cryptography.RandomNumberGenerator]::GetBytes(24)).ToLowerInvariant()
}

function Get-HandoffProfile([string] $Project) {
    if ($Project -notmatch '^flower-handoff-[a-z0-9]+(?:-[a-z0-9]+)*$') {
        throw 'Specify an isolated project name beginning with flower-handoff-.'
    }
    $dir = Join-Path $HandoffRoot ".runtime/$Project"
    $config = Join-Path $dir 'profile.json'
    $secrets = Join-Path $dir 'private.env'
    $ports = Join-Path $dir 'ports.yml'
    if (!(Test-Path -LiteralPath $config) -or !(Test-Path -LiteralPath $secrets) -or !(Test-Path -LiteralPath $ports)) {
        throw 'Run SETUP.ps1 for this profile first.'
    }
    $profile = Get-Content -Raw -LiteralPath $config | ConvertFrom-Json
    if ($profile.project -ne $Project) { throw 'Stored profile name does not match the requested project.' }
    $profile | Add-Member NoteProperty directory $dir
    $profile | Add-Member NoteProperty secretFile $secrets
    $profile | Add-Member NoteProperty portsFile $ports
    $profile
}

function Set-HandoffEnvironment($Profile) {
    $settings = Get-Content -Raw -LiteralPath $Profile.secretFile | ConvertFrom-StringData
    foreach ($setting in $settings.GetEnumerator()) {
        [Environment]::SetEnvironmentVariable($setting.Key, $setting.Value, 'Process')
    }
    $env:APP_ENV = 'local'
    $env:APP_DEBUG = 'false'
    $env:APP_URL = "http://127.0.0.1:$($Profile.http)"
    $env:MONGODB_URI = "mongodb://127.0.0.1:$($Profile.mongo)/?directConnection=true&replicaSet=tienRS"
    $env:MONGODB_DATABASE = $AcademicDb
    $env:NOSQL_COMPOSE_PROJECT = $Profile.project
    $env:NOSQL_ENABLED = 'true'
    $env:NOSQL_STRICT_SRS = 'true'
    $env:NOSQL_BRIDGE_URL = "http://127.0.0.1:$($Profile.bridge)"
    $env:NOSQL_REDIS_PORT = [string]$Profile.redis
    $env:NOSQL_REDIS_HOST = '127.0.0.1'
    $env:NOSQL_REDIS_PREFIX = 'flower:academic:'
    $env:SESSION_DRIVER = 'redis'
    $env:SESSION_CONNECTION = 'flower'
    $env:MAIL_MAILER = 'smtp'
    $env:MAIL_HOST = '127.0.0.1'
    $env:MAIL_PORT = [string]$Profile.smtp
    $env:MAIL_FROM_ADDRESS = 'shop@example.test'
    $env:NOSQL_HTTP_PORT = [string]$Profile.http
    $env:NOSQL_HTTP_WORKER_BASE = [string]($Profile.http + 1)
    $env:NOSQL_HTTP_WORKERS = '2'
    $env:NOSQL_HTTP_QUIET = '1'
    $env:XDEBUG_MODE = 'off'
}

function Invoke-HandoffCompose($Profile, [string[]] $Arguments) {
    Invoke-Checked docker (@('compose','--project-name',$Profile.project,'--env-file',$Profile.secretFile,
                              '-f',(Join-Path $HandoffRoot 'compose.nosql.yml'),
                              '-f',(Join-Path $HandoffRoot 'compose.nosql.academic.yml'),
                              '-f',$Profile.portsFile,'--profile','academic') + $Arguments)
}

function Get-HandoffService($Profile, [string] $Service) {
    $container = Invoke-HandoffCompose $Profile @('ps','-q',$Service)
    if (@($container).Count -ne 1 -or $container -notmatch '^[0-9a-f]{12,64}$') {
        throw "Expected one running $Service container in $($Profile.project)."
    }
    $container
}

function Invoke-HandoffMongo($Profile, [string] $Code) {
    $container = Get-HandoffService $Profile 'mongo'
    Invoke-Checked docker @('exec',$container,'mongosh','--quiet','--port','27018',$AcademicDb,'--eval',$Code)
}

function Invoke-HandoffRedis($Profile, [string[]] $Arguments) {
    $container = Get-HandoffService $Profile 'redis'
    Invoke-Checked docker (@('exec',$container,'sh','-c','export REDISCLI_AUTH="$REDIS_PASSWORD"; exec redis-cli -n 0 --raw "$@"','handoff') + $Arguments)
}

function Invoke-HandoffCql($Profile, [string] $Code) {
    $container = Get-HandoffService $Profile 'cassandra'
    Invoke-Checked docker @('exec',$container,'bash','/flower/cqlsh-app.sh','--no-color','-e',$Code)
}

function Invoke-HandoffCypher($Profile, [string] $Code) {
    $container = Get-HandoffService $Profile 'neo4j'
    Invoke-Checked docker @('exec',$container,'sh','-c',
        'export NEO4J_USERNAME=neo4j NEO4J_PASSWORD="${NEO4J_AUTH#*/}"; exec cypher-shell -d neo4j --format plain "$1"','handoff',$Code)
}

function Import-HandoffFile([string] $Container, [string] $Source, [string[]] $Command) {
    $destination = '/tmp/flower-handoff-' + [Guid]::NewGuid().ToString('N') + '-' + (Split-Path -Leaf $Source)
    Invoke-Checked docker @('cp',$Source,"${Container}:$destination")
    try {
        Invoke-Checked docker (@('exec',$Container) + $Command + @($destination))
    } finally {
        Invoke-Checked docker @('exec',$Container,'rm','-f',$destination)
    }
}
