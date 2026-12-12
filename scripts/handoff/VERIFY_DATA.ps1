#Requires -Version 7.4
param([string] $ProjectName = 'flower-handoff-member')
. "$PSScriptRoot/Common.ps1"
$profile = Get-HandoffProfile $ProjectName
$manifest = Get-Content -Raw -LiteralPath (Join-Path $HandoffData 'DATASET_MANIFEST.json') | ConvertFrom-Json -AsHashtable

function Assert-Matching($Actual,$Expected,[string] $Label) {
    if ("$Actual" -cne "$Expected") { throw "Mismatch for $Label. Expected $Expected; observed $Actual." }
}

$source = Invoke-HandoffMongo $profile @'
const names=db.getCollectionNames().filter(n=>n!=="migrations");
const counts=Object.fromEntries(names.map(name=>[name,db.getCollection(name).countDocuments()]));
const users=new Set(db.users.find({}, {_id:1}).toArray().map(u=>String(u._id)));
const products=new Set(db.products.find({}, {code:1}).toArray().map(p=>p.code));
const categories=new Set(db.categories.find({}, {code:1}).toArray().map(c=>c.code));
const orders=db.orders.find().sort({order_code:1}).toArray();
const ranks={};
const sales={};
const lines=[];
const voucherUses={};
const ledger={};
const viewCounts=Object.fromEntries(db.nosql_outbox.aggregate([
  {$match:{kind:"product.viewed",pending:false,state:"completed"}},
  {$group:{_id:"$data.product",total:{$sum:1}}}
]).toArray().map(row=>[row._id,row.total]));
let references=true;
for(const product of db.products.find()){
  references &&= categories.has(product.category.code);
}
for(const o of orders){
  const user=String(o.user_id);
  const buyerInDataset=users.has(user);
  references &&= buyerInDataset && o.items.every(i=>products.has(i.product_code) && Number(i.quantity)>0);
  references &&= Number(o.subtotal_amount)===o.items.reduce((n,i)=>n+Number(i.price)*Number(i.quantity),0);
  references &&= Number(o.total_amount)===Number(o.subtotal_amount)-Number(o.discount_amount);
  if(o.voucher_reserved){
    voucherUses[o.voucher_code]=(voucherUses[o.voucher_code]||0)+1;
    const key=o.voucher_code+"|"+user;
    ledger[key]=(ledger[key]||0)+1;
  }
  if(o.status!=="Cancelled")for(const i of o.items)lines.push([o.order_code,i.product_code,Number(i.quantity)].join("|"));
  if(o.status!=="Completed")continue;
  const day=o.completed_at.toISOString().slice(0,10);
  for(const i of o.items){
    for(const bucket of [day.replaceAll("-",""),"month:"+day.slice(0,7).replace("-","")]){
      ranks[bucket]??={};
      ranks[bucket][i.product_code]=(ranks[bucket][i.product_code]||0)+Number(i.quantity);
    }
    const key=[day,o.order_code,i.product_code].join("|");
    sales[key]=Number(i.quantity);
  }
}
const vouchers=db.vouchers.find().toArray().every(v=>Number(v.used)===(voucherUses[v.code]||0))
  && db.voucher_customers.find().toArray().every(v=>Number(v.used)===ledger[v.code+"|"+v.customer])
  && db.voucher_customers.countDocuments()===Object.keys(ledger).length;
print(JSON.stringify({counts,references,vouchers,ranks,sales,viewCounts,lines:lines.sort(),
    enabledLogins:db.users.countDocuments({username:{$in:["academic_admin","academic_01"]},password:{$type:"string"}}),
    mongoVersion:db.version()}));
'@ | ConvertFrom-Json -AsHashtable
foreach ($name in $manifest.mongo.Keys) { Assert-Matching $source.counts[$name] $manifest.mongo[$name] "MongoDB $name" }
Assert-Matching $source.references $true 'MongoDB references, quantities and totals'
Assert-Matching $source.vouchers $true 'voucher ledger'
Assert-Matching $source.enabledLogins 2 'initialized demo logins'

$redisKeys = @(Invoke-HandoffRedis $profile @('--scan','--pattern','flower:academic:*') | Where-Object {$_})
Assert-Matching $redisKeys.Count (($manifest.redis.Values | Measure-Object -Sum).Sum) 'Redis key count'
$probe = @{
    'views:product:AC-PVN297'='string'; 'metrics:cache'='hash'; "recent:$($manifest.sample_user)"='list'
    "bestseller:$($manifest.rank_days[0])"='zset'; 'view-events:AC-PVN297'='set'
}
foreach ($key in $probe.Keys) {
    Assert-Matching (Invoke-HandoffRedis $profile @('TYPE',"flower:academic:$key")) $probe[$key] "Redis type $key"
}
$viewCodes = @($source.viewCounts.Keys)
$countsByProduct = @(Invoke-HandoffRedis $profile (@('MGET') + ($viewCodes | ForEach-Object {"flower:academic:views:product:$_"})))
Assert-Matching $countsByProduct.Count $viewCodes.Count 'Redis view count entries'
for ($i=0; $i -lt $viewCodes.Count; $i++) {
    Assert-Matching $countsByProduct[$i] $source.viewCounts[$viewCodes[$i]] "Redis vs MongoDB views $($viewCodes[$i])"
}
Assert-Matching $source.ranks.Count $manifest.ranking.Count 'ranking periods'
foreach ($period in $source.ranks.Keys) {
    $actual = @(Invoke-HandoffRedis $profile @('ZRANGE',"flower:academic:bestseller:$period",'0','-1','WITHSCORES'))
    $expected = $source.ranks[$period]
    Assert-Matching $actual.Count (2 * $expected.Count) "Redis ranking length $period"
    for ($i=0;$i -lt $actual.Count;$i+=2) {
        $code=$actual[$i]
        Assert-Matching $actual[$i+1] $expected[$code] "Redis vs MongoDB $period $code"
        Assert-Matching $actual[$i+1] $manifest.ranking[$period][$code] "Redis vs manifest $period $code"
    }
}

$tables = @($manifest.cassandra.Keys)
$counts = @(Invoke-HandoffCql $profile (($tables | ForEach-Object {"SELECT COUNT(*) FROM flower_analytics.$_;"}) -join ' ') |
    Where-Object { $_ -match '^\s*\d+\s*$' })
Assert-Matching $counts.Count $tables.Count 'Cassandra table count'
for ($i=0; $i -lt $tables.Count; $i++) { Assert-Matching $counts[$i].Trim() $manifest.cassandra[$tables[$i]] "Cassandra $($tables[$i])" }
$timeline = Invoke-HandoffCql $profile "SELECT status FROM flower_analytics.order_events_by_order WHERE order_code='$($manifest.sample_order)';"
Assert-Matching (@($timeline | Where-Object { $_ -match '\b(Completed|Shipped|Processing|Pending)\b' }).Count) $manifest.timeline_rows 'sample Cassandra timeline'
$sales = Invoke-HandoffCql $profile 'SELECT bucket,order_code,product_code,quantity FROM flower_analytics.sales_events_by_day;'
$sales = @($sales | Where-Object { $_ -match '^\s*\d{4}-\d{2}-\d{2}\s+\|' })
Assert-Matching $sales.Count $source.sales.Count 'Cassandra sales row count'
foreach ($row in $sales) {
    $fields = @($row.Split('|') | ForEach-Object {$_.Trim()})
    $key = $fields[0..2] -join '|'
    Assert-Matching $fields[3] $source.sales[$key] "Cassandra vs MongoDB $key"
}
foreach ($kind in 'nodes','relationships') {
    $query = if ($kind -eq 'nodes') {'MATCH (n) UNWIND labels(n) AS name RETURN name,count(*) AS total;'} else {'MATCH ()-[r]->() RETURN type(r) AS name,count(*) AS total;'}
    $result= @(Invoke-HandoffCypher $profile $query | Where-Object {$_ -match '^"[^"]+",\s*\d+$'})
    Assert-Matching $result.Count $manifest.neo4j[$kind].Count "Neo4j $kind families"
    foreach ($row in $result) {
        $name,$count=$row.Split(',')
        Assert-Matching $count.Trim() $manifest.neo4j[$kind][$name.Trim('"')] "Neo4j $kind $name"
    }
}
$wrongRevisions = Invoke-HandoffCypher $profile 'MATCH (o:PurchaseOrder) WHERE o.revision IS NULL OR o.revision <> CASE o.status WHEN "Pending" THEN 0 WHEN "Processing" THEN 1 WHEN "Shipped" THEN 2 WHEN "Completed" THEN 3 WHEN "Cancelled" THEN 4 ELSE -1 END RETURN count(o) AS incorrect;' | Select-Object -Last 1
Assert-Matching $wrongRevisions 0 'Neo4j order lifecycle revisions'
$graphLines = @(Invoke-HandoffCypher $profile 'MATCH (o:PurchaseOrder)-[r:CONTAINS]->(p:Product) RETURN o.code+"|"+p.code+"|"+toString(r.quantity) AS line ORDER BY line;' |
    Where-Object {$_ -match '^"[^"]+"$'} | ForEach-Object {$_.Trim('"')})
Assert-Matching ($graphLines -join "`n") ($source.lines -join "`n") 'Neo4j vs MongoDB order quantities'
$rec = @(Invoke-HandoffCypher $profile "MATCH (:Product {code:'AC-PVN297'})<-[:CONTAINS]-(o)-[:CONTAINS]->(p) WHERE p.code <> 'AC-PVN297' RETURN p.code,count(DISTINCT o) AS score ORDER BY score DESC LIMIT 5;")
if ($rec.Count -lt 2) { throw 'Academic recommendation is empty.' }
Write-Host "Dataset $($manifest.dataset_version) verified on $ProjectName. MongoDB $($source.mongoVersion); keys $($redisKeys.Count); ranked periods $($source.ranks.Count); Cassandra sales $($sales.Count); Neo4j lines $($graphLines.Count)."
