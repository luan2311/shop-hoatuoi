#Requires -Version 7.4
param(
    [string] $ProjectName = 'flower-handoff-member',
    [ValidateRange(1024,65523)][int] $BasePort = 28100
)
. "$PSScriptRoot/Common.ps1"
Set-Location $HandoffRoot
if ($ProjectName -notmatch '^flower-handoff-[a-z0-9]+(?:-[a-z0-9]+)*$') { throw 'Invalid handoff project name.' }
foreach ($program in 'docker','php','composer','node','npm') { $null = Get-Command $program -ErrorAction Stop }
Invoke-Checked docker @('info','--format','{{.ServerVersion}}')
Invoke-Checked docker @('compose','version')
Invoke-Checked php @('--ri','mongodb') | Select-Object -First 4
Invoke-Checked composer @('--version')
Invoke-Checked node @('--version')
Invoke-Checked npm @('--version')
$env:XDEBUG_MODE = 'off'
$folder = Join-Path $HandoffRoot ".runtime/$ProjectName"
if (!(Test-Path -LiteralPath (Join-Path $folder 'profile.json'))) {
    if (docker ps -aq --filter "label=com.docker.compose.project=$ProjectName") {
        throw 'A Compose project already uses this name. Choose a different ProjectName.'
    }
    $range = $BasePort..($BasePort+10)
    $listeners = @(Get-NetTCPConnection -State Listen -ErrorAction SilentlyContinue |
        Where-Object LocalPort -In $range | Select-Object -ExpandProperty LocalPort -Unique)
    if ($listeners.Count) { throw "Ports already in use: $($listeners -join ', '). Choose a different BasePort." }
    New-Item -ItemType Directory -Path $folder -Force | Out-Null
    $p = [ordered]@{project=$ProjectName; mongo=$BasePort; redis=$BasePort+1; cassandra=$BasePort+2
        neoHttp=$BasePort+3; bolt=$BasePort+4; bridge=$BasePort+5; smtp=$BasePort+6; http=$BasePort+7; mailHttp=$BasePort+11}
    if (Get-NetTCPConnection -State Listen -LocalPort $p.mailHttp -ErrorAction SilentlyContinue) {
        throw 'Mailpit HTTP port already in use. Choose a different BasePort.'
    }
    @(
        'APP_KEY=base64:'+[Convert]::ToBase64String([Security.Cryptography.RandomNumberGenerator]::GetBytes(32))
        'NOSQL_REDIS_PASSWORD='+(New-HandoffSecret)
        'NOSQL_NEO4J_PASSWORD='+(New-HandoffSecret)
        'NOSQL_CASSANDRA_ADMIN_PASSWORD='+(New-HandoffSecret)
        'NOSQL_CASSANDRA_APP_PASSWORD='+(New-HandoffSecret)
        'NOSQL_BRIDGE_TOKEN='+(New-HandoffSecret)
        'NOSQL_HANDOFF_ADMIN_PASSWORD='+(New-HandoffSecret)
        'NOSQL_HANDOFF_CUSTOMER_PASSWORD='+(New-HandoffSecret)
    ) | Set-Content -LiteralPath (Join-Path $folder 'private.env') -Encoding ascii
    @"
services:
  mongo:
    ports: !override ["127.0.0.1:$($p.mongo):27018"]
  redis:
    ports: !override ["127.0.0.1:$($p.redis):6379"]
  cassandra:
    ports: !override ["127.0.0.1:$($p.cassandra):9042"]
  neo4j:
    ports: !override ["127.0.0.1:$($p.neoHttp):7474", "127.0.0.1:$($p.bolt):7687"]
    environment:
      NEO4J_server_bolt_advertised__address: localhost:$($p.bolt)
  bridge:
    ports: !override ["127.0.0.1:$($p.bridge):8080"]
  mailpit:
    ports: !override ["127.0.0.1:$($p.smtp):1025", "127.0.0.1:$($p.mailHttp):8025"]
"@ | Set-Content -LiteralPath (Join-Path $folder 'ports.yml') -Encoding ascii
    $p | ConvertTo-Json | Set-Content -LiteralPath (Join-Path $folder 'profile.json') -Encoding ascii
}
$profile = Get-HandoffProfile $ProjectName
Set-HandoffEnvironment $profile
if (!(Test-Path -LiteralPath '.env')) { Copy-Item -LiteralPath '.env.example' -Destination '.env' }
Invoke-Checked composer @('install','--no-interaction','--prefer-dist')
Invoke-Checked npm @('ci','--no-audit','--no-fund')
Invoke-Checked npm @('run','build')
Invoke-HandoffCompose $profile @('up','-d','--wait','--wait-timeout','240','mongo','redis','cassandra')
Invoke-HandoffCompose $profile @('up','-d','--wait','--wait-timeout','240','neo4j','bridge','mailpit')
& "$PSScriptRoot/IMPORT_ALL_DATABASES.ps1" -ProjectName $ProjectName
Invoke-Checked php @('artisan','migrate','--path=database/migrations/mongodb','--force')
if (!(Test-Path -LiteralPath 'public/storage')) {
    Invoke-Checked php @('artisan','storage:link','--no-interaction')
}
& "$PSScriptRoot/VERIFY_DATA.ps1" -ProjectName $ProjectName
Write-Host "Demo logins academic_admin and academic_01. Read their generated values locally in .runtime/$ProjectName/private.env."
