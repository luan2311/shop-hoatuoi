#Requires -Version 7.4
param([string] $ProjectName = 'flower-handoff-member')
. "$PSScriptRoot/Common.ps1"
Set-Location $HandoffRoot
$profile = Get-HandoffProfile $ProjectName
Set-HandoffEnvironment $profile
$manifest = Get-Content -Raw -LiteralPath (Join-Path $HandoffData 'DATASET_MANIFEST.json') | ConvertFrom-Json -AsHashtable
$lock = [IO.File]::Open((Join-Path $profile.directory 'import.lock'),'OpenOrCreate','ReadWrite','None')
try {
    $receipt = Join-Path $profile.directory 'import.json'
    if (Test-Path -LiteralPath $receipt) { throw 'This target already has an import receipt. Use a new project for another import.' }
    $names = '01_MongoDB_Data.js','02_Redis_Data.redis','03_Cassandra_Data.cql','04_Neo4j_Data.cypher'
    foreach ($name in $names) {
        $hash = Get-FileHash -LiteralPath (Join-Path $HandoffData $name) -Algorithm SHA256
        if ($hash.Hash -ine $manifest.files[$name].sha256) { throw "Invalid dataset checksum for $name." }
    }
    $mongo = Get-HandoffService $profile 'mongo'
    $redis = Get-HandoffService $profile 'redis'
    $cassandra = Get-HandoffService $profile 'cassandra'
    $neo4j = Get-HandoffService $profile 'neo4j'
    $checks = @(
        (Invoke-HandoffMongo $profile 'print(db.getCollectionInfos().length)')
        (Invoke-HandoffRedis $profile @('DBSIZE'))
        (Invoke-HandoffCypher $profile 'MATCH (n) RETURN count(n) AS nodes;' | Select-Object -Last 1)
    )
    if ($checks.Count -ne 3 -or @($checks | Where-Object { $_.Trim() -ne '0' }).Count) {
        throw 'MongoDB, Redis DB 0 or Neo4j contains data. No import was started.'
    }
    $cqlProbe = ($manifest.cassandra.Keys | ForEach-Object { "SELECT COUNT(*) FROM flower_analytics.$_ LIMIT 1;" }) -join ' '
    $probe = @(Invoke-HandoffCql $profile $cqlProbe | Where-Object { $_ -match '^\s*\d+\s*$' })
    if ($probe.Count -ne $manifest.cassandra.Count -or @($probe | Where-Object {$_.Trim() -ne '0'}).Count) {
        throw 'Cassandra keyspace contains rows or could not be verified. No import was started.'
    }
    Import-HandoffFile $mongo (Join-Path $HandoffData $names[0]) @('env','NOSQL_HANDOFF_IMPORT=academic-clean',
        'mongosh','--quiet','--port','27018',$AcademicDb,'--file')

    $resp = Join-Path $profile.directory ('redis-' + [Guid]::NewGuid().ToString('N') + '.resp')
    try {
        $buffer = [Text.StringBuilder]::new()
        foreach ($line in Get-Content -LiteralPath (Join-Path $HandoffData $names[1])) {
            if ($line -notmatch '^(SET|HSET|RPUSH|SADD|ZADD|EXPIRE) flower:academic:[A-Za-z0-9:_-]+(?: [A-Za-z0-9:._-]+)+$') {
                throw 'Redis export contains an unsupported token or key outside the academic namespace.'
            }
            $tokens = $line.Split(' ')
            [void]$buffer.Append('*').Append($tokens.Count).Append("`r`n")
            foreach ($token in $tokens) {
                [void]$buffer.Append('$').Append($token.Length).Append("`r`n").Append($token).Append("`r`n")
            }
        }
        [IO.File]::WriteAllText($resp,$buffer.ToString(),[Text.Encoding]::ASCII)
        Import-HandoffFile $redis $resp @('sh','-c',
            'export REDISCLI_AUTH="$REDIS_PASSWORD"; exec redis-cli -n 0 --pipe < "$1"','handoff')
    } finally {
        if (Test-Path -LiteralPath $resp) { Remove-Item -LiteralPath $resp }
    }
    Import-HandoffFile $cassandra (Join-Path $HandoffData $names[2]) @('bash','-c',@'
set -eu
umask 077
credentials=$(mktemp)
trap 'rm -f "$credentials"' EXIT
printf '[PlainTextAuthProvider]\nusername = flower_operator\npassword = %s\n' "$FLOWER_CASSANDRA_ADMIN_PASSWORD" > "$credentials"
cqlsh --disable-history --no-color --credentials "$credentials" -f "$1"
'@,'handoff')
    Import-HandoffFile $neo4j (Join-Path $HandoffData $names[3]) @('sh','-c',
        'export NEO4J_USERNAME=neo4j NEO4J_PASSWORD="${NEO4J_AUTH#*/}"; exec cypher-shell --fail-fast -d neo4j -f "$1"','handoff')
    Invoke-Checked php @('artisan','tinker','--execute',@'
$collection = DB::connection('mongodb')->getDatabase()->users;
foreach (['academic_admin' => 'NOSQL_HANDOFF_ADMIN_PASSWORD', 'academic_01' => 'NOSQL_HANDOFF_CUSTOMER_PASSWORD'] as $name => $key) {
    $password = getenv($key);
    if (strlen($password) < 12 || $collection->updateOne(['username' => $name, 'password' => ['$exists' => false]], ['$set' => ['password' => Hash::make($password)]])->getModifiedCount() !== 1) {
        throw new RuntimeException('Demo account initialization did not complete.');
    }
}
'@)
    [ordered]@{dataset=$manifest.dataset_version; project=$ProjectName; completedUtc=[DateTime]::UtcNow.ToString('o')} |
        ConvertTo-Json | Set-Content -LiteralPath $receipt -Encoding utf8
    Write-Host 'All four native files imported.'
} finally {
    $lock.Dispose()
}
