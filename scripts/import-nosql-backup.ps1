param(
    [Parameter(Mandatory)][string] $Manifest,
    [switch] $Academic
)
$ErrorActionPreference = 'Stop'
Set-Location (Split-Path $PSScriptRoot -Parent)
$manifestFile = (Resolve-Path -LiteralPath $Manifest).Path
$location = Split-Path -Parent $manifestFile
$definitions = @{mongo='mongo.archive.gz'; redis='dump.rdb'; cassandra='cassandra.tar.gz'; neo4j='neo4j.dump'}
$rows = @(Get-Content -LiteralPath $manifestFile -Raw | ConvertFrom-Json)
if ($rows.Count -ne 4) { throw 'The manifest must describe exactly four stores.' }
foreach ($store in $definitions.Keys) {
    $match = @($rows | Where-Object database -eq $store)
    if ($match.Count -ne 1 -or $match[0].status -ne 'PASS' -or $match[0].archive -cne $definitions[$store]) {
        throw "Missing or invalid entry for $store."
    }
    $file = Join-Path $location $definitions[$store]
    if ((Get-Item -LiteralPath $file).Length -ne [long]$match[0].bytes -or
        (Get-FileHash -LiteralPath $file -Algorithm SHA256).Hash -ine $match[0].sha256) {
        throw "Integrity check failed for $store."
    }
}

function Docker-Cmd {
    $output = & docker @args
    if ($LASTEXITCODE -ne 0) { throw 'Docker command failed.' }
    return $output
}
function Wait-Local([scriptblock] $Check) {
    for ($i=0; $i -lt 80; $i++) {
        if (& $Check) { return }
        Start-Sleep -Seconds 2
    }
    throw 'The import target did not become ready.'
}

$stamp = (Get-Date -AsUTC -Format 'yyyyMMddHHmmss') + '-' + [Guid]::NewGuid().ToString('N').Substring(0, 6)
$staging = (New-Item -ItemType Directory -Path "vendor-runtime/nosql-imports/$stamp").FullName
$results = foreach ($store in @('mongo','redis','cassandra','neo4j')) {
    $target = "flower-import-$store-$stamp"
    $file = Join-Path $location $definitions[$store]
    $started = $false
    try {
        $count = switch ($store) {
            'mongo' {
                $sourceName = if ($Academic) { 'shop_hoatuoi_nosql_academic' } else { 'shop_hoatuoi_nosql_demo' }
                $targetName = "shop_hoatuoi_import_$($stamp.Replace('-','_'))"
                Docker-Cmd run -d --name $target mongo:8.0 | Out-Null
                $started = $true
                Wait-Local { docker exec $target mongosh --quiet --eval 'quit(db.hello().ok === 1 ? 0 : 1)' 2>$null | Out-Null; $LASTEXITCODE -eq 0 }
                Docker-Cmd cp $file ('{0}:/tmp/restore.gz' -f $target) | Out-Null
                Docker-Cmd exec $target mongorestore --archive=/tmp/restore.gz --gzip "--nsFrom=$sourceName.*" "--nsTo=$targetName.*" --stopOnError | Out-Null
                Docker-Cmd exec $target mongosh $targetName --quiet --eval 'print(db.products.countDocuments())'
            }
            'redis' {
                Docker-Cmd run -d --name $target --mount "type=bind,source=$location,target=/backup,readonly" redis:7.4-alpine redis-server --dir /backup --appendonly no --save '""' | Out-Null
                $started = $true
                Wait-Local { (docker exec $target redis-cli ping 2>$null) -eq 'PONG' }
                & (Join-Path $PSScriptRoot 'clear-restored-redis-state.ps1') -Container $target | Out-Null
                Docker-Cmd exec $target redis-cli DBSIZE
            }
            'cassandra' {
                $archiveList = & tar -tzf $file
                if ($LASTEXITCODE -ne 0 -or @($archiveList).Count -eq 0) { throw 'Empty or invalid Cassandra archive.' }
                if (@($archiveList | Where-Object { $_ -cnotmatch '^sstables/(?:[a-z][a-z0-9_]+/(?:[a-zA-Z0-9_-][a-zA-Z0-9._-]*)?)?$' }).Count) {
                    throw 'Unsupported Cassandra archive member.'
                }
                $archiveTypes = & tar -tvzf $file
                if ($LASTEXITCODE -ne 0 -or @($archiveTypes | Where-Object { $_ -notmatch '^[-d]' }).Count) {
                    throw 'Only regular files and directories are accepted.'
                }
                & tar -xzf $file -C $staging
                if ($LASTEXITCODE -ne 0) { throw 'Failed to extract the Cassandra archive.' }
                Docker-Cmd run -d --name $target -e MAX_HEAP_SIZE=512M -e HEAP_NEWSIZE=128M -e CASSANDRA_CLUSTER_NAME=FlowerImport cassandra:4.1.12 | Out-Null
                $started = $true
                Wait-Local { docker exec $target cqlsh -e 'SELECT release_version FROM system.local' 2>$null | Out-Null; $LASTEXITCODE -eq 0 }
                Get-Content database/nosql/bridge/schema.cql -Raw | docker exec -i $target cqlsh | Out-Null
                if ($LASTEXITCODE -ne 0) { throw 'Could not create the target Cassandra schema.' }
                foreach ($table in Get-ChildItem -LiteralPath (Join-Path $staging 'sstables') -Directory) {
                    $paths = @(Docker-Cmd exec $target find '/var/lib/cassandra/data/flower_analytics' -maxdepth 1 -name "$($table.Name)-*")
                    if ($paths.Count -ne 1) { throw "Missing target table directory: $($table.Name)." }
                    foreach ($part in Get-ChildItem -LiteralPath $table.FullName -File | Where-Object { $_.Extension -in '.db','.txt','.crc32' }) {
                        Docker-Cmd cp $part.FullName ('{0}:{1}/{2}' -f $target, $paths[0], $part.Name) | Out-Null
                    }
                    Docker-Cmd exec $target nodetool refresh flower_analytics $table.Name | Out-Null
                }
                $values = Docker-Cmd exec $target cqlsh -e 'SELECT COUNT(*) FROM flower_analytics.order_events_by_order;'
                @($values | ForEach-Object {$_.Trim()} | Where-Object { $_ -match '^\d+$' })[0]
            }
            'neo4j' {
                $volume = "$target-data"
                Docker-Cmd volume create $volume | Out-Null
                Docker-Cmd run --rm --mount "type=volume,src=$volume,dst=/data" --mount "type=bind,source=$location,target=/backup,readonly" --entrypoint neo4j-admin neo4j:5.26-community database load neo4j --from-path=/backup | Out-Null
                Docker-Cmd run -d --name $target --mount "type=volume,src=$volume,dst=/data" -e NEO4J_AUTH=none -e NEO4J_server_memory_heap_initial__size=192m -e NEO4J_server_memory_heap_max__size=384m -e NEO4J_server_memory_pagecache_size=128m neo4j:5.26-community | Out-Null
                $started = $true
                Wait-Local { docker exec $target cypher-shell 'RETURN 1' 2>$null | Out-Null; $LASTEXITCODE -eq 0 }
                $values = Docker-Cmd exec $target cypher-shell --format plain 'MATCH (n) RETURN count(n) AS nodes'
                @($values | Where-Object { $_ -match '^\d+$' })[-1]
            }
        }
        if ($null -eq $count -or $count -notmatch '^\d+$') { throw 'The import read-back could not be parsed.' }
        if ($Academic -and [int]$count -eq 0) { throw 'The academic import read-back is empty.' }
        [PSCustomObject]@{database=$store;status='PASS';target=$target;readback_count=[int]$count}
    } catch {
        [PSCustomObject]@{database=$store;status='FAIL';target=$target;error=$_.Exception.Message}
    } finally {
        if ($started) { Docker-Cmd stop $target | Out-Null }
    }
}
$results | ConvertTo-Json -Depth 5 | Tee-Object -FilePath (Join-Path $staging 'import-results.json')
if (@($results | Where-Object status -ne 'PASS').Count -gt 0) { exit 1 }
