param(
    [ValidateSet('mongo','redis','cassandra','neo4j')][string[]] $Database = @('mongo','redis','cassandra','neo4j'),
    [ValidatePattern('^flower-nosql[a-z0-9]*(?:-[a-z0-9]+)*$')][string] $ProjectName = 'flower-nosql',
    [string] $ComposeOverride,
    [switch] $Academic,
    [switch] $BackupOnly
)
$ErrorActionPreference = 'Stop'
Set-Location (Split-Path $PSScriptRoot -Parent)
$stamp = (Get-Date -AsUTC -Format 'yyyyMMddHHmmss')
$folder = (New-Item -Path "vendor-runtime/nosql02-backups/$stamp" -ItemType Directory -Force).FullName
$compose = @('compose','-p',$ProjectName,'--env-file','.env.nosql.local','-f','compose.nosql.yml')
$cassandraClient = @('cqlsh')
docker exec "$ProjectName-cassandra-1" test -f /flower/cqlsh-app.sh 2>$null
if ($LASTEXITCODE -eq 0) {
    $cassandraClient = @('bash','/flower/cqlsh-app.sh')
    $compose += @('-f','compose.nosql.academic.yml')
}
if ($ComposeOverride) { $compose += @('-f', (Resolve-Path -LiteralPath $ComposeOverride).Path) }
function Docker-Cmd {
    $result = & docker @args
    if ($LASTEXITCODE -ne 0) { throw 'Docker command failed. See the native command output.' }
    return $result
}
function Wait-Database([scriptblock] $probe) {
    for ($attempt = 0; $attempt -lt 70; $attempt++) {
        if (& $probe) { return }
        Start-Sleep -Seconds 2
    }
    throw 'Restore target did not become ready.'
}
function Assert-Equal($source, $target) {
    if (($source -join "`n") -cne ($target -join "`n")) { throw "Restore comparison differed.`n$source`n$target" }
}
$results = foreach ($store in $Database) {
    $target = "flower-restore-$store-$stamp"
    $watch = [Diagnostics.Stopwatch]::new()
    $live = "$ProjectName-$store-1"
    $data = @{}
    $archive = $null
    $started = $false
    try {
        switch ($store) {
            'mongo' {
                $sourceDb = if ($Academic) { 'shop_hoatuoi_nosql_academic' } else { 'shop_hoatuoi_nosql_demo' }
                $restoreDb = "shop_hoatuoi_restore_$stamp"
                $product = if ($Academic) { 'AC-PVN297' } else { 'PVN297' }
                $check = 'const collections={}; for(const info of db.getCollectionInfos().sort((a,b)=>a.name.localeCompare(b.name))){const c=db[info.name];collections[info.name]={count:c.countDocuments(),validator:info.options.validator??null,indexes:c.getIndexes().sort((a,b)=>a.name.localeCompare(b.name)).map(x=>[x.name,x.key,!!x.unique,x.expireAfterSeconds??null])};} print(JSON.stringify({collections,sample:db.products.findOne({code:"__PRODUCT__"},{_id:0,code:1,stock:1,price:1})}));'.Replace('__PRODUCT__',$product)
                $before = Docker-Cmd exec $live mongosh --port 27018 $sourceDb --quiet --eval $check
                $archive = Join-Path $folder 'mongo.archive.gz'
                Docker-Cmd exec $live mongodump --port 27018 --db $sourceDb "--archive=/tmp/mongo-$stamp.gz" --gzip | Out-Null
                Docker-Cmd cp "${live}:/tmp/mongo-$stamp.gz" $archive | Out-Null
                if ($BackupOnly) { $data = @{before=($before | ConvertFrom-Json)}; break }
                $watch.Start()
                Docker-Cmd run -d --name $target mongo:8.0 | Out-Null
                $started = $true
                Wait-Database { docker exec $target mongosh --quiet --eval 'db.adminCommand({ping:1})' 2>$null | Out-Null; $LASTEXITCODE -eq 0 }
                Docker-Cmd cp $archive "${target}:/tmp/restore.gz" | Out-Null
                Docker-Cmd exec $target mongorestore --archive=/tmp/restore.gz --gzip "--nsFrom=$sourceDb.*" "--nsTo=$restoreDb.*" --stopOnError | Out-Null
                $watch.Stop()
                $after = Docker-Cmd exec $target mongosh $restoreDb --quiet --eval $check
                Assert-Equal $before $after
                $data = @{ before = $before | ConvertFrom-Json; after = $after | ConvertFrom-Json }
            }
            'redis' {
                $key = "flower:restore-probe:$stamp"
                $cli = 'REDISCLI_AUTH="$REDIS_PASSWORD" exec redis-cli "$@"'
                Docker-Cmd exec $live sh -c $cli sh SET $key restore-check EX 1800 | Out-Null
                $before = @('DBSIZE',"TYPE $key","GET $key",'TYPE flower:metrics:cache','HGET flower:metrics:cache product_hit','TYPE flower:views:product:TIEN-DEMO-01','GET flower:views:product:TIEN-DEMO-01') | docker exec -i $live sh -c $cli
                if ($LASTEXITCODE -ne 0) { throw 'Source Redis readback failed.' }
                Docker-Cmd exec $live sh -c $cli sh SAVE | Out-Null
                $archive = Join-Path $folder 'dump.rdb'
                Docker-Cmd cp "${live}:/data/dump.rdb" $archive | Out-Null
                if ($BackupOnly) { $data = @{key_count_before=[int]$before[0]}; break }
                $watch.Start()
                Docker-Cmd run -d --name $target --mount "type=bind,source=$folder,target=/backup,readonly" redis:7.4-alpine redis-server --dir /backup --appendonly no --save '""' | Out-Null
                $started = $true
                Wait-Database { (docker exec $target redis-cli ping 2>$null) -eq 'PONG' }
                $watch.Stop()
                $after = @('DBSIZE',"TYPE $key","GET $key",'TYPE flower:metrics:cache','HGET flower:metrics:cache product_hit','TYPE flower:views:product:TIEN-DEMO-01','GET flower:views:product:TIEN-DEMO-01') | docker exec -i $target redis-cli
                if ($LASTEXITCODE -ne 0) { throw 'Restored Redis readback failed.' }
                Assert-Equal $before $after
                $ttl = [int](Docker-Cmd exec $target redis-cli TTL $key)
                if ($ttl -le 0 -or $ttl -gt 1800) { throw 'Restored expiration differs.' }
                $discarded = & (Join-Path $PSScriptRoot 'clear-restored-redis-state.ps1') -Container $target
                $data = @{ key_count_before = [int]$before[0]; key_count_after = [int]$after[0]; readback = $after; ttl_seconds = $ttl; transient_keys_discarded = $discarded }
            }
            'cassandra' {
                $keyspace = 'flower_analytics'
                $tables = @(Docker-Cmd exec $live @cassandraClient -e "SELECT table_name FROM system_schema.tables WHERE keyspace_name='flower_analytics';" |
                    ForEach-Object { $_.Trim() } | Where-Object { $_ -match '^[a-z][a-z0-9_]+$' -and $_ -ne 'table_name' } | Sort-Object)
                if ($tables.Count -lt 4) { throw 'Cassandra table inventory is incomplete.' }
                $sampleOrder = if ($Academic) { 'AC-HD-0001' } else { 'HD-01M9G74KWZXEHYS1GFZ5X4CNPA' }
                $orderQuery = "SELECT kind,status FROM flower_analytics.order_events_by_order WHERE order_code='$sampleOrder';"
                $checks = ($tables | ForEach-Object { "SELECT COUNT(*) FROM $keyspace.$_; " }) -join ''
                $checks += $orderQuery
                $before = Docker-Cmd exec $live @cassandraClient -e $checks
                $snap = "restore_$stamp"
                Docker-Cmd exec $live nodetool snapshot -t $snap $keyspace | Out-Null
                Get-Content database/nosql/queries/cassandra-export.cql -Raw | docker exec -i $live @cassandraClient | Out-Null
                if ($LASTEXITCODE -ne 0) { throw 'Cassandra CSV export failed.' }
                $snapshotFolder = (New-Item -Path (Join-Path $folder 'sstables') -ItemType Directory).FullName
                foreach ($table in $tables) {
                    $paths = Docker-Cmd exec $live find "/var/lib/cassandra/data/$keyspace" -maxdepth 1 -name "$table-*"
                    $sourcePath = @($paths)[0]
                    if (-not $sourcePath) { throw "Source table directory missing for $table." }
                    Docker-Cmd cp "${live}:${sourcePath}/snapshots/$snap" (Join-Path $snapshotFolder $table) | Out-Null
                }
                $archive = Join-Path $folder 'cassandra.tar.gz'
                tar -czf $archive -C $folder sstables
                if ($LASTEXITCODE -ne 0) { throw 'Snapshot archive failed.' }
                Docker-Cmd cp "${live}:/tmp/flower-order-events.csv" (Join-Path $folder 'cassandra-order-events.csv') | Out-Null
                if ($BackupOnly) { $data = @{tables=$tables; before=$before}; break }
                $watch.Start()
                Docker-Cmd run -d --name $target -e MAX_HEAP_SIZE=512M -e HEAP_NEWSIZE=128M -e CASSANDRA_CLUSTER_NAME=FlowerRestore cassandra:4.1.12 | Out-Null
                $started = $true
                Wait-Database { docker exec $target cqlsh -e 'SELECT release_version FROM system.local' 2>$null | Out-Null; $LASTEXITCODE -eq 0 }
                Get-Content database/nosql/bridge/schema.cql -Raw | docker exec -i $target cqlsh
                if ($LASTEXITCODE -ne 0) { throw 'Restore schema failed.' }
                foreach ($table in $tables) {
                    $path = @(Docker-Cmd exec $target find "/var/lib/cassandra/data/$keyspace" -maxdepth 1 -name "$table-*")[0]
                    if (-not $path) { throw "Target table directory missing for $table." }
                    foreach ($file in (Get-ChildItem (Join-Path $snapshotFolder $table) -File | Where-Object Name -Match '^.+\.(db|txt|crc32)$' | Where-Object Name -NE 'schema.cql')) {
                        Docker-Cmd cp $file.FullName "${target}:${path}/$($file.Name)" | Out-Null
                    }
                    Docker-Cmd exec $target nodetool refresh $keyspace $table | Out-Null
                }
                $watch.Stop()
                $after = Docker-Cmd exec $target cqlsh -e $checks
                Assert-Equal $before $after
                $data = @{ tables = $tables; before = $before; after = $after }
            }
            'neo4j' {
                $check = "MATCH (n) RETURN labels(n) AS label,count(*) AS total ORDER BY label; MATCH ()-[r]->() RETURN type(r),count(*) ORDER BY type(r); SHOW CONSTRAINTS YIELD name RETURN name ORDER BY name; MATCH (:Product {code:'TIEN-DEMO-01'})<-[:BOUGHT]-(u:User)-[:BOUGHT]->(p:Product) WHERE p.code <> 'TIEN-DEMO-01' RETURN DISTINCT p.code ORDER BY p.code;"
                $query = 'exec cypher-shell --format plain -u neo4j -p "${NEO4J_AUTH#*/}" "$1"'
                $before = Docker-Cmd exec $live sh -c $query sh $check
                try {
                    Docker-Cmd @compose stop neo4j | Out-Null
                    Docker-Cmd @compose run --rm --no-deps --entrypoint neo4j-admin -v "${folder}:/backup" neo4j database dump neo4j --to-path=/backup | Out-Null
                } finally {
                    Docker-Cmd @compose up -d --wait neo4j | Out-Null
                }
                $archive = Join-Path $folder 'neo4j.dump'
                if ($BackupOnly) { $data = @{before=$before}; break }
                $watch.Start()
                $volume = "$target-data"
                Docker-Cmd volume create $volume | Out-Null
                Docker-Cmd run --rm -v "${volume}:/data" -v "${folder}:/backup:ro" --entrypoint neo4j-admin neo4j:5.26-community database load neo4j --from-path=/backup | Out-Null
                Docker-Cmd run -d --name $target -v "${volume}:/data" -e NEO4J_AUTH=none -e NEO4J_server_memory_heap_initial__size=192m -e NEO4J_server_memory_heap_max__size=384m -e NEO4J_server_memory_pagecache_size=128m neo4j:5.26-community | Out-Null
                $started = $true
                Wait-Database { docker exec $target cypher-shell 'RETURN 1' 2>$null | Out-Null; $LASTEXITCODE -eq 0 }
                $watch.Stop()
                $after = Docker-Cmd exec $target cypher-shell --format plain $check
                Assert-Equal $before $after
                $data = @{ before = $before; after = $after }
            }
        }
        $image = Docker-Cmd inspect --format '{{.Config.Image}}' $live
        $result = [ordered]@{
            database=$store; status='PASS'; archive=(Split-Path $archive -Leaf); bytes=(Get-Item -LiteralPath $archive).Length
            sha256=(Get-FileHash -LiteralPath $archive -Algorithm SHA256).Hash.ToLowerInvariant()
            image=$image; utc=$stamp; mode=$(if ($BackupOnly) {'backup'} else {'restore-check'})
            restore_seconds=[math]::Round($watch.Elapsed.TotalSeconds,3); verification=$data
        }
    } catch {
        $result = [ordered]@{ database=$store; status='FAIL'; error=$_.Exception.Message }
    } finally {
        if ($started) { Docker-Cmd stop $target | Out-Null }
    }
    $result | ConvertTo-Json -Depth 10 | Set-Content (Join-Path $folder "$store.json")
    [PSCustomObject]$result
}
$results | ConvertTo-Json -Depth 10 | Tee-Object -FilePath (Join-Path $folder 'manifest.json')
if (@($results | Where-Object status -ne PASS).Count -gt 0) { exit 1 }
if ($Database.Count -eq 4) {
    $roots = @('public/images', 'storage/app/public/products', 'database/seeders/assets') |
        Where-Object { Test-Path -LiteralPath $_ }
    $file = Join-Path $folder 'product-assets.tar.gz'
    tar -czf $file @roots
    if ($LASTEXITCODE -ne 0) { throw 'Could not archive product assets.' }
    $report = [ordered]@{ archive = 'product-assets.tar.gz'; sha256 = (Get-FileHash -LiteralPath $file -Algorithm SHA256).Hash.ToLowerInvariant(); verified = $false }
    if (-not $BackupOnly) {
        $restoreAssets = (New-Item -Path (Join-Path $folder 'asset-restore') -ItemType Directory).FullName
        tar -xzf $file -C $restoreAssets
        if ($LASTEXITCODE -ne 0) { throw 'Could not restore product assets.' }
        $count = 0
        $sourceRoot = (Get-Location).Path
        foreach ($root in $roots) {
            foreach ($asset in Get-ChildItem -LiteralPath $root -File -Recurse -Force) {
                $relative = [IO.Path]::GetRelativePath($sourceRoot, $asset.FullName)
                $targetHash = (Get-FileHash -LiteralPath (Join-Path $restoreAssets $relative)).Hash
                Assert-Equal (Get-FileHash -LiteralPath $asset.FullName).Hash $targetHash
                $count++
            }
        }
        $report.restored_files = $count
        $report.verified = $true
    }
    $report | ConvertTo-Json | Set-Content (Join-Path $folder 'assets.json')
}
