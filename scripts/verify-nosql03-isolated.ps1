param(
    [Parameter(Mandatory)][string] $Checkout,
    [ValidatePattern('^flower-nosql03-[a-z0-9]+$')][string] $Project = 'flower-nosql03-clean'
)
$ErrorActionPreference = 'Stop'
$Checkout = (Resolve-Path -LiteralPath $Checkout).Path
if (Test-Path -LiteralPath (Join-Path $Checkout '.env')) { throw 'Supply a fresh checkout without .env.' }
if (!(Test-Path -LiteralPath (Join-Path $Checkout 'vendor/autoload.php')) -or
    !(Test-Path -LiteralPath (Join-Path $Checkout 'public/build/manifest.json'))) {
    throw 'Run composer install and the locked npm build in the fresh checkout first.'
}
$existing = docker volume ls --filter "label=com.docker.compose.project=$project" --quiet
if ($LASTEXITCODE -ne 0 -or $existing) { throw 'The isolated project is not empty or Docker is unavailable.' }

function Invoke-Checked([scriptblock] $operation) {
    & $operation
    if ($LASTEXITCODE -ne 0) { throw "Native process failed ($LASTEXITCODE): $operation" }
}

Push-Location $Checkout
try {
    $env:NOSQL_REDIS_PASSWORD = [Guid]::NewGuid().ToString('N')
    $env:NOSQL_NEO4J_PASSWORD = [Guid]::NewGuid().ToString('N')
    $env:NOSQL_BRIDGE_TOKEN = [Guid]::NewGuid().ToString('N')
    $env:NOSQL_ACADEMIC_PASSWORD = [Guid]::NewGuid().ToString('N')
    $env:DB_CONNECTION = 'mongodb'
    $env:MONGODB_URI = 'mongodb://127.0.0.1:27029/?replicaSet=tienRS&directConnection=true'
    $env:MONGODB_DATABASE = 'shop_hoatuoi_nosql_demo'
    $env:NOSQL_ENABLED = 'true'
    $env:NOSQL_REDIS_PORT = '6390'
    $env:NOSQL_REDIS_PREFIX = 'flower:academic:'
    $env:NOSQL_BRIDGE_URL = 'http://127.0.0.1:8790'
    $env:NOSQL_COMPOSE_PROJECT = $project
    $env:APP_ENV = 'local'
    Copy-Item .env.example .env
    New-Item -ItemType Directory -Force .runtime | Out-Null
    @"
services:
  mongo:
    ports: !override ["127.0.0.1:27029:27018"]
  redis:
    ports: !override ["127.0.0.1:6390:6379"]
  cassandra:
    ports: !override ["127.0.0.1:9153:9042"]
  neo4j:
    ports: !override ["127.0.0.1:7495:7474", "127.0.0.1:7708:7687"]
    environment:
      NEO4J_server_bolt_advertised__address: localhost:7708
  bridge:
    ports: !override ["127.0.0.1:8790:8080"]
"@ | Set-Content .runtime/nosql03-ports.yml
    $arguments = @('compose','-p',$project,'-f','compose.nosql.yml','-f','.runtime/nosql03-ports.yml')

    Invoke-Checked { docker @arguments up -d --build --wait }
    Invoke-Checked { php artisan key:generate --force }
    Invoke-Checked { php artisan storage:link }
    Invoke-Checked { php artisan migrate --path=database/migrations/mongodb --force }
    Invoke-Checked { php artisan flowers:import-samples --target=shop_hoatuoi_nosql_demo --apply }
    $env:MONGODB_DATABASE = 'shop_hoatuoi_nosql_academic'
    Invoke-Checked { php artisan migrate --path=database/migrations/mongodb --force }
    Invoke-Checked { php artisan nosql:seed-academic }
    Invoke-Checked { php artisan nosql:health }
    Invoke-Checked { php artisan nosql:reconcile --backfill }
    Invoke-Checked { php artisan nosql:sync --limit=1000 }
    Invoke-Checked { php artisan schedule:list }
    Invoke-Checked { php artisan schedule:run }
    Invoke-Checked { mongosh $env:MONGODB_URI --quiet --eval 'const d=db.getSiblingDB("shop_hoatuoi_nosql_academic"); const counts={products:d.products.countDocuments(),orders:d.orders.countDocuments(),views:d.nosql_outbox.countDocuments({kind:"product.viewed"}),pending:d.nosql_outbox.countDocuments({pending:true})}; printjson(counts); if(counts.products!==80||counts.orders!==210||counts.views!==1050||counts.pending!==0) quit(1);' }
    @"
const { spawn } = require('node:child_process');
const { resolve } = require('node:path');
const router = resolve('vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php');
const server = spawn('php', ['-S','127.0.0.1:8097',router], {cwd:resolve('public'),stdio:'ignore',windowsHide:true});
(async () => {
    for (let attempt = 0; attempt < 20; attempt++) {
        const response = await fetch('http://127.0.0.1:8097/api/products/AC-PVN297/info').catch(() => null);
        if (response?.status === 200) {
            const data = await response.json();
            if (!data.success || !data.product) throw new Error('Unexpected product response');
            console.log('Fresh isolated HTTP product API: 200, AC-PVN297 returned.');
            return;
        }
        await new Promise(done => setTimeout(done, 250));
    }
    throw new Error('Fresh product API did not become ready');
})().catch(error => { console.error(error.message); process.exitCode = 1; }).finally(() => server.kill());
"@ | node
    if ($LASTEXITCODE -ne 0) { throw 'Fresh HTTP check failed.' }
} finally {
    if (Test-Path -LiteralPath '.runtime/nosql03-ports.yml') {
        docker compose -p $project -f compose.nosql.yml -f .runtime/nosql03-ports.yml stop
    }
    Pop-Location
}
