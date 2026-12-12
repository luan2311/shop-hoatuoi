
from pathlib import Path
from uuid import uuid4
import subprocess as sp
import json,re,datetime as dt,os
project=os.environ.get("NOSQL_COMPOSE_PROJECT", "")
handoff=re.fullmatch(r"flower-handoff-[a-z0-9-]*qa[a-z0-9-]*", project) is not None
assert project=="flower-nosql07-lab" or handoff, "Use an isolated acceptance lab"
out=Path(os.environ.get("NOSQL_NATIVE_EVIDENCE_FILE","docs/nosql/evidence/nosql-07/native-results.json"))
out.parent.mkdir(parents=True, exist_ok=True)
token="nosql07-"+uuid4().hex[:12]
records=[]
def docker(s,cmd,inp=None):
    r=sp.run(["docker","exec",*(["-i"] if inp is not None else []),project+"-"+s+"-1",*cmd],input=inp,text=True,encoding="utf-8",capture_output=True,timeout=80)
    if r.returncode: raise RuntimeError(r.stderr.strip()+" "+r.stdout[-400:])
    return r.stdout.strip()
academic="shop_hoatuoi_nosql_academic"
fixture="nosql07_native_"+token.split("-")[1]
def mongo(code,db=academic):
    return docker("mongo",["mongosh","--quiet","--port","27018",db,"--eval","print(JSON.stringify("+code+"));"])
def redis(code):
    return docker("redis",["sh","-c",'export REDISCLI_AUTH="$REDIS_PASSWORD"; exec redis-cli --raw'],code+"\n")
def cql(code):
    return docker("cassandra",["bash","/flower/cqlsh-app.sh","--no-color","-k","flower_analytics","-e",code])
def graph(code):
    return docker("neo4j",["sh","-c",'export NEO4J_USERNAME=neo4j; NEO4J_PASSWORD=$(printf %s "$NEO4J_AUTH" | cut -d/ -f2-); export NEO4J_PASSWORD; exec cypher-shell -d neo4j --format verbose'],code+"\n")
def run(ident,cmd,do,test):
    try:
        result=do()
        status="PASS" if test(result) else "FAIL"
    except Exception as exc:
        status,result="FAIL",str(exc)
    records.append(dict(id=ident,command=cmd,status=status,output=result))
    out.write_text(json.dumps(dict(profile=project,fixture=fixture,records=records),ensure_ascii=False,indent=2),encoding="utf8")
    print(ident,status,flush=True)
def contains(part): return lambda s: part in s
def pat(regex): return lambda s: bool(re.search(regex,s,re.M))
if handoff:
    manifest=json.loads(Path("database/handoff/DATASET_MANIFEST.json").read_text(encoding="utf8"))
    buyer=manifest["sample_user"]
    view=dt.datetime.fromisoformat(manifest["view_day"]+"T00:00:00+00:00")
    rank=manifest["rank_days"][-1]
else:
    ctx=json.loads(mongo("""(() => {
  const o=db.orders.findOne({order_code:'AC-HD-0001'});
  const v=db.nosql_outbox.find({kind:'product.viewed','data.product':'AC-PVN297'}).sort({at:-1}).limit(1).next();
  const r=db.nosql_outbox.find({kind:'order.status','data.status':'Completed'}).sort({at:-1}).limit(1).next();
  return [String(o.user_id),Number(v.at),Number(r.at)];
})()"""))
    buyer,vt,rt=ctx
    view=dt.datetime.fromtimestamp(vt/1000,dt.timezone.utc)
    rank=dt.datetime.fromtimestamp(rt/1000,dt.timezone.utc).strftime("%Y%m%d")
day,month=view.strftime("%Y-%m-%d"),view.strftime("%Y-%m")
tp=view.isoformat(timespec="milliseconds").replace("+00:00","Z")
end=(view.date()+dt.timedelta(days=1)).isoformat()
m=[
('db.products.findOne({code:"AC-PVN297"},{_id:0,code:1,name:1})',lambda x:x["code"]=="AC-PVN297"),
('db.products.find({stock:{$gt:0}},{_id:0,code:1,price:1}).sort({price:1,code:1}).skip(5).limit(5).toArray()',lambda x:len(x)==5),
('db.orders.find({items:{$elemMatch:{product_code:"AC-PVN297",quantity:{$gte:2}}}},{_id:0,order_code:1}).limit(4).toArray()',bool),
('(() => {db.fixture.insertOne({code:"@F@",stock:9}); return db.fixture.findOne({code:"@F@"},{_id:0});})()',lambda x:x["stock"]==9),
('db.fixture.findOneAndUpdate({code:"@F@"},{$set:{price:120000}},{projection:{_id:0},returnDocument:"after"})',lambda x:x["price"]==120000),
('db.orders.aggregate([{$match:{status:"Completed"}},{$group:{_id:{$dateToString:{format:"%Y-%m",date:"$order_date",timezone:"UTC"}},revenue:{$sum:"$total_amount"}}},{$sort:{_id:1}}]).toArray()',lambda x:bool(x) and all(row["revenue"]>0 for row in x)),
('db.orders.aggregate([{$match:{status:"Completed"}},{$unwind:"$items"},{$group:{_id:"$items.product_code",units:{$sum:"$items.quantity"}}},{$sort:{units:-1,_id:1}},{$limit:5}]).toArray()',lambda x:len(x)==5 and x[0]["units"]>=x[-1]["units"]),
('[4,6].map(q => db.fixture.updateOne({code:"@F@",stock:{$gte:q}},{$inc:{stock:-q}}).modifiedCount)',lambda x:x==[1,0]),
('(() => {const p=db.products.find({code:"AC-PVN297"}).explain("executionStats"); return {docs:p.executionStats.totalDocsExamined,plan:p.queryPlanner.winningPlan};})()',lambda x:x["docs"]==1 and "code_1" in str(x["plan"])),
('[db.fixture.deleteOne({code:"@F@"}).deletedCount,db.fixture.countDocuments({code:"@F@"})]',lambda x:x==[1,0])]
for i,(line,test) in enumerate(m,1):
    db=fixture if "@F@" in line else academic
    line=line.replace("@F@",token)
    run(f"M{i:02}",f"// Kết nối database {db}\nprint(JSON.stringify({line}));",lambda:mongo(line,db),lambda s:test(json.loads(s)))
p="flower:query-fixture:"+token+":"
lua="if redis.call('GET',KEYS[1]) == ARGV[1] then return redis.call('DEL',KEYS[1]) end return 0"
key="flower:academic:bestseller:"+rank
keys=docker("redis",["sh","-c",'export REDISCLI_AUTH="$REDIS_PASSWORD"; exec redis-cli --scan --pattern "flower:academic:bestseller:20*"'])
for candidate in sorted(keys.splitlines(), reverse=True):
    position=redis("ZREVRANK "+candidate+" AC-PVN297")
    if position.isdecimal() and int(position)<5:
        key=candidate
        break
r=[
('GET flower:academic:views:product:AC-PVN297',lambda s:int(s)>0),
(f'HSET {p}metrics hit 5 miss 2\nEXPIRE {p}metrics 300\nHGETALL {p}metrics',lambda s:"hit\n5" in s and "miss\n2" in s),
(f'RPUSH {p}pack HD1 HD2\nEXPIRE {p}pack 300\nLPOP {p}pack\nLRANGE {p}pack 0 -1',lambda s:s.endswith("HD1\nHD2")),
(f'SADD {p}fans KH1 KH1 KH2\nEXPIRE {p}fans 300\nSMEMBERS {p}fans',lambda s:set(s.splitlines()[-2:])=={"KH1","KH2"}),
(f'SET {p}product demo EX 180\nTTL {p}product',lambda s:0<int(s.splitlines()[-1])<=180),
(f'INCR {p}views\nEXPIRE {p}views 300\nINCR {p}views',lambda s:s=="1\n1\n2"),
(f'MULTI\nINCR {p}views\nHSET {p}audit processed 1\nEXPIRE {p}audit 300\nEXEC',lambda s:s.endswith("3\n1\n1")),
(f'EVAL "{lua}" 1 {p}product newer\nEVAL "{lua}" 1 {p}product demo\nEXISTS {p}product',lambda s:s=="0\n1\n0"),
(f'ZRANGE {key} 0 4 REV WITHSCORES\nZREVRANK {key} AC-PVN297',lambda s:"AC-PVN297" in s and 0<=int(s.splitlines()[-1])<5)]
for i,(line,test) in enumerate(r,1): run(f"R{i:02}",line,lambda:redis(line),test)
def pubsub():
    proc=sp.Popen(["docker","exec",project+"-redis-1","sh","-c",'export REDISCLI_AUTH="$REDIS_PASSWORD"; exec redis-cli --raw SUBSCRIBE "$1"',"sh",p+"notice"],stdout=sp.PIPE,text=True,encoding="utf8")
    from threading import Thread
    from queue import Queue
    q=Queue()
    def read():
        for line in proc.stdout: q.put(line.strip())
    Thread(target=read,daemon=True).start()
    try:
        head=[q.get(timeout=10) for _ in range(3)]
        assert head[0]=="subscribe"
        result=redis(f'PUBLISH {p}notice order-changed')
        return "\n".join([result,*[q.get(timeout=10) for _ in range(3)]])
    finally:
        proc.terminate()
        proc.wait(timeout=8)
run("R10",f"# A\nSUBSCRIBE {p}notice\n# B\nPUBLISH {p}notice order-changed",pubsub,lambda s:s=="1\nmessage\n"+p+"notice\norder-changed")
k=f"user_id='{token}' AND bucket='{month}' AND at='{tp}' AND event_id='{token}'"
sel=f"SELECT product_code FROM views_by_user_month WHERE {k};"
ins=f"INSERT INTO views_by_user_month (user_id,bucket,at,event_id,product_code) VALUES ('{token}','{month}','{tp}'"
where=f"WHERE product_code='AC-PVN297' AND bucket='{day}'"
add=f"{ins},'{token}','AC-PVN297') IF NOT EXISTS USING TTL 300;"
c=[
(f"{ins},'{token}','AC-PVN297') USING TTL 300;\n{sel}",contains("AC-PVN297")),
("SELECT status,at FROM order_events_by_order WHERE order_code='AC-HD-0001';",lambda s:"Pending" in s and "Completed" in s),
(f"UPDATE views_by_user_month USING TTL 300 SET product_code='FIXTURE' WHERE {k};\n{sel}",contains("FIXTURE")),
(f"DELETE FROM views_by_user_month WHERE {k};\n{sel}",contains("(0 rows)")),
(f"SELECT at,event_id FROM views_by_product_day {where} LIMIT 5;",pat(r"\([1-5] rows?\)")),
(f"SELECT at FROM views_by_product_day {where} AND at >= '{day}T00:00:00Z' AND at < '{end}T00:00:00Z' LIMIT 10;",pat(r"\((?:[1-9]|10) rows?\)")),
(f"SELECT TTL(user_id) AS remaining FROM views_by_product_day {where} LIMIT 5;",lambda s:bool(ns:=re.findall(r"^\s*(\d+)\s*$",s,re.M)) and all(0<int(n)<=7776000 for n in ns)),
(f"SELECT kind,subject FROM activity_by_user_month WHERE user_id='{buyer}' AND bucket='{month}' LIMIT 8;",pat(r"\([1-8] rows?\)")),
(f"SERIAL CONSISTENCY LOCAL_SERIAL;\n{add}\n{add}",pat(r"(?is)true.*false")),
(f"BEGIN UNLOGGED BATCH\n{ins},'{token}1','AC-PVN297') USING TTL 300;\n{ins},'{token}2','AC-PVN297') USING TTL 300;\nAPPLY BATCH;\nSELECT event_id FROM views_by_user_month WHERE user_id='{token}' AND bucket='{month}';",contains("(3 rows)"))]
for i,(line,test) in enumerate(c,1):
    line="CONSISTENCY LOCAL_ONE;\n"+line
    run(f"C{i:02}",line,lambda:cql(line),test)
n=[
("MATCH (p:Product {code:'AC-PVN297'}) RETURN p.code AS code;",contains("AC-PVN297")),
("MATCH (:Product {code:'AC-PVN297'})-[:IN_CATEGORY]->(c:Category) RETURN c.code AS code;",contains('"AC-')),
(f"CREATE (f:AcademicQueryFixture {{id:'{token}'}}) RETURN f.id AS id;",contains(token)),
(f"MATCH (f:AcademicQueryFixture {{id:'{token}'}}) SET f.ready=true RETURN f.ready AS ready;",pat(r"(?i)\btrue\b")),
((f"MATCH (f:AcademicQueryFixture {{id:'{token}'}}), (p:Product {{code:'AC-PVN297'}})\nMERGE (f)-[r:ACADEMIC_CHECKED]->(p) RETURN count(r) AS edges;\n")*2,lambda x:re.findall(r"(?m)^\|\s*(\d+)\s*\|\s*$",x)==["1","1"]),
("MATCH (:Product {code:'AC-PVN297'})<-[:BOUGHT]-(u:User)-[:BOUGHT]->(p:Product)\nWHERE p.code <> 'AC-PVN297' RETURN p.code AS code, count(DISTINCT u) AS score ORDER BY score DESC, code LIMIT 5;",contains('"AC-')),
(f"MATCH (:User {{id:'{buyer}'}})-[:VIEWED|BOUGHT]->(:Product)-[:IN_CATEGORY]->(:Category)<-[:IN_CATEGORY]-(p:Product)\nRETURN p.code AS code, count(*) AS score ORDER BY score DESC, code LIMIT 5;",contains('"AC-')),
("MATCH (u:User)-[:BOUGHT]->(p:Product) WHERE p.code STARTS WITH 'AC-'\nRETURN p.code AS code, count(DISTINCT u) AS buyers ORDER BY buyers DESC, code LIMIT 5;",lambda x:len(re.findall(r'(?m)^\| "AC-',x))==5),
("PROFILE MATCH (p:Product {code:'AC-PVN297'}) RETURN p.code;\nEXPLAIN MATCH (p:Product {code:'AC-PVN297'}) RETURN p.code;",lambda x:"IndexSeek" in x and "AC-PVN297" in x),
(f"MATCH (f:AcademicQueryFixture {{id:'{token}'}}) DETACH DELETE f;\nMATCH (f:AcademicQueryFixture {{id:'{token}'}}) RETURN count(f) AS remaining;",pat(r"(?m)^\| 0\s+\|$"))]
for i,(line,test) in enumerate(n,1): run(f"N{i:02}",line,lambda:graph(line),test)
print("PASS",sum(r["status"]=="PASS" for r in records),"/ 40",flush=True)
if handoff:
    mongo("db.fixture.drop()",fixture)
    cql(f"DELETE FROM views_by_user_month WHERE user_id='{token}' AND bucket='{month}';")
    redis(f"DEL {p}metrics {p}pack {p}fans {p}views {p}audit {p}product")
    graph(f"MATCH (f:AcademicQueryFixture {{id:'{token}'}}) DETACH DELETE f;")
    raise SystemExit(0 if len(records)==40 and all(r["status"]=="PASS" for r in records) else 1)

