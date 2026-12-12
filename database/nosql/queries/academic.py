"""Run read examples and isolated mutations against the real local academic dataset."""
import json
import math
import os
import time
from datetime import datetime, timedelta, timezone
from pathlib import Path
from uuid import uuid4

from cassandra import ConsistencyLevel
from cassandra.cluster import Cluster
from cassandra.query import BatchStatement, BatchType
from neo4j import GraphDatabase
from pymongo import MongoClient, ReturnDocument, UpdateOne
from redis import Redis

OUT = Path(os.environ.get("FLOWER_EVIDENCE", "/evidence"))
OUT.mkdir(parents=True, exist_ok=True)
mongo = MongoClient("mongodb://mongo:27018/?directConnection=true", serverSelectionTimeoutMS=5000)
db = mongo.shop_hoatuoi_nosql_academic
redis = Redis(host="redis", password=os.environ["NOSQL_REDIS_PASSWORD"], decode_responses=True)
cluster = Cluster(["cassandra"])
session = cluster.connect("flower_analytics")
session.default_consistency_level = ConsistencyLevel.LOCAL_ONE
driver = GraphDatabase.driver("bolt://neo4j:7687", auth=("neo4j", os.environ["NOSQL_NEO4J_PASSWORD"]))

product = "AC-PVN297"
order = db.orders.find_one({"order_code": "AC-HD-0001"})
assert order and db.orders.count_documents({}) >= 200, "Seed academic data first"
buyer = str(order["user_id"])
latest_view = db.nosql_outbox.find_one({"kind": "product.viewed", "data.product": product}, sort=[("at", -1)])
view_date = datetime.fromtimestamp(latest_view["at"] / 1000, timezone.utc)
day = view_date.strftime("%Y-%m-%d")
month = view_date.strftime("%Y-%m")
completed = db.nosql_outbox.find_one({"kind": "order.status", "data.status": "Completed"}, sort=[("at", -1)])
ranking = "flower:academic:bestseller:" + datetime.fromtimestamp(completed["at"] / 1000, timezone.utc).strftime("%Y%m%d")
probe = f"academic-probe-{uuid4().hex[:12]}"
prefix = "flower:query-fixture:" + probe + ":"
records = []


def demo(id, ap, description, expected, read, check):
    try:
        actual = read()
        passed = bool(check(actual))
        row = dict(id=id, access_pattern=ap, business=description, expected=expected, actual=actual,
                   status="PASS" if passed else "FAIL")
    except Exception as error:
        row = dict(id=id, access_pattern=ap, business=description, expected=expected,
                   actual=f"{type(error).__name__}: {error}", status="FAIL")
    records.append(row)
    print(id, row["status"])


def graph(cypher, **params):
    return driver.execute_query(cypher, parameters_=params, database_="neo4j")


def cypher(cypher_text, **params):
    return [record.data() for record in graph(cypher_text, **params).records]


def cql(query, args=()):
    prepared = session.prepare(query)
    prepared.consistency_level = ConsistencyLevel.LOCAL_ONE
    return [row._asdict() for row in session.execute(prepared, args)]


def tally(rows):
    return len(rows) > 0


fixture = db.academic_query_fixture
fixture.create_index("code", unique=True)
args = (product, day)
demo("M01", "AP-CATALOG", "Tìm hoa theo mã", "Một sản phẩm đúng mã", lambda: db.products.find_one({"code": product}, {"_id": 0, "code": 1, "name": 1}), lambda x: x["code"] == product)
demo("M02", "AP-CATALOG", "Lọc hoa còn hàng, sắp xếp giá và phân trang", "Trang 2 có năm sản phẩm theo giá", lambda: list(db.products.find({"stock": {"$gt": 0}}, {"_id": 0, "code": 1, "price": 1}).sort([("price", 1), ("code", 1)]).skip(5).limit(5)), lambda x: len(x) == 5 and [float(str(y["price"])) for y in x] == sorted(float(str(y["price"])) for y in x))
demo("M03", "AP-ORDER", "Tìm đơn có mã hoa và số lượng trong cùng dòng hàng", "Có đơn chứa hoa được chọn", lambda: list(db.orders.find({"items":{"$elemMatch":{"product_code":product,"quantity":{"$gte":2}}}}, {"_id":0,"order_code":1}).limit(4)), tally)
demo("M04", "AP-CATALOG", "Thêm sản phẩm mẫu độc lập", "Tồn kho ban đầu 9", lambda: (fixture.insert_one({"code":probe,"stock":9}),fixture.find_one({"code":probe},{"_id":0}))[1], lambda x: x["stock"] == 9)
demo("M05", "AP-CATALOG", "Sửa giá và đọc lại sản phẩm mẫu", "Giá được đổi thành 120000", lambda: fixture.find_one_and_update({"code":probe},{"$set":{"price":120000}},projection={"_id":0},return_document=ReturnDocument.AFTER), lambda x:x["price"]==120000)
demo("M06", "AP-REVENUE", "Tổng hợp doanh thu hoàn thành theo tháng UTC", "Doanh thu tháng dương", lambda: list(db.orders.aggregate([{"$match":{"status":"Completed"}},{"$group":{"_id":{"$dateToString":{"format":"%Y-%m","date":"$order_date","timezone":"UTC"}},"revenue":{"$sum":"$total_amount"}}},{"$sort":{"_id":1}}])), lambda x: tally(x) and all(row["revenue"]>0 for row in x))
demo("M07", "AP-REVENUE", "Xếp hạng hoa theo số lượng bán hoàn thành", "Năm mã hoa có số lượng giảm dần", lambda: list(db.orders.aggregate([{"$match":{"status":"Completed"}},{"$unwind":"$items"},{"$group":{"_id":"$items.product_code","units":{"$sum":"$items.quantity"}}},{"$sort":{"units":-1,"_id":1}},{"$limit":5}])), lambda x: len(x)==5 and x[0]["units"]>=x[-1]["units"])
demo("M08", "AP-CHECKOUT", "Trừ kho nguyên tử có điều kiện chống âm kho", "Trừ 4 và từ chối trừ thêm 6", lambda: [fixture.update_one({"code":probe,"stock":{"$gte":qty}},{"$inc":{"stock":-qty}}).modified_count for qty in [4,6]], lambda x:x==[1,0])
demo("M09", "AP-CATALOG", "Kiểm tra chỉ mục và số bản ghi đọc khi tra mã", "Dùng code_1 và đọc đúng một tài liệu", lambda: (lambda plan:{"keys":plan["executionStats"]["totalKeysExamined"],"docs":plan["executionStats"]["totalDocsExamined"],"plan":plan["queryPlanner"]["winningPlan"]})(db.products.find({"code":product}).explain()), lambda x:x["docs"]==1 and "code_1" in str(x["plan"]))
demo("M10", "AP-CATALOG", "Xóa sản phẩm mẫu bằng mã duy nhất", "Một tài liệu bị xóa, mã không còn", lambda: [fixture.delete_one({"code":probe}).deleted_count,fixture.count_documents({"code":probe})], lambda x:x==[1,0])

demo("R01", "AP-VIEW-COUNT", "Đọc tổng lượt xem của hoa", "Bộ đếm lớn hơn 0", lambda: int(redis.get("flower:academic:views:product:"+product) or 0), lambda x:x>0)
demo("R02", "AP-CACHE", "Bộ đếm hit/miss dạng hash trong namespace riêng", "Giá trị hit 5", lambda: (redis.hset(prefix+"metrics",mapping={"hit":5,"miss":2}),redis.hgetall(prefix+"metrics"))[1], lambda x:x["hit"]=="5")
demo("R03", "AP-QUEUE-DEMO", "Danh sách đóng gói FIFO dùng để minh họa", "Đơn đầu tiên được lấy trước", lambda: (redis.rpush(prefix+"pack","HD1","HD2"),redis.lpop(prefix+"pack"),redis.lrange(prefix+"pack",0,-1))[1:], lambda x:x==("HD1",["HD2"]))
demo("R04", "AP-INTEREST-DEMO", "Tập khách quan tâm chỉ giữ mã một lần", "Hai mã khách duy nhất", lambda: (redis.sadd(prefix+"fans","KH1","KH1","KH2"),sorted(redis.smembers(prefix+"fans")))[1], lambda x:x==["KH1","KH2"])
demo("R05", "AP-CACHE", "Giới hạn TTL của cache sản phẩm mẫu", "TTL từ 1 đến 180 giây", lambda: (redis.set(prefix+"product","demo",ex=180),redis.ttl(prefix+"product"))[1], lambda x:0<x<=180)
demo("R06", "AP-VIEW-COUNT", "Tăng lượt xem nguyên tử bằng INCR", "Hai lần tăng sinh giá trị 1 và 2", lambda:[redis.incr(prefix+"views"),redis.incr(prefix+"views")], lambda x:x==[1,2])
def transaction():
    with redis.pipeline(transaction=True) as pipe:
        return pipe.incr(prefix+"views").hset(prefix+"audit","processed",1).execute()
demo("R07", "AP-SYNC", "Gộp ghi bộ đếm và audit trong MULTI/EXEC", "Hai lệnh được thực thi cùng giao dịch", transaction, lambda x:x==[3,1])
def cache_cas():
    script = "if redis.call('GET',KEYS[1]) == ARGV[1] then return redis.call('DEL',KEYS[1]) end return 0"
    return [redis.eval(script,1,prefix+"product","newer"),redis.eval(script,1,prefix+"product","demo"),redis.exists(prefix+"product")]
demo("R08", "AP-CACHE", "Lua chỉ xóa cache nếu phiên bản cache còn khớp", "Thao tác sai phiên bản không xóa; phiên bản đúng xóa một khóa", cache_cas, lambda x:x==[0,1,0])
demo("R09", "AP-RANK", "Đọc top hoa bán chạy ZSET và thứ hạng", "Danh sách giảm dần; hoa chủ lực trong top 5", lambda: {"top":redis.zrevrange(ranking,0,4,withscores=True),"rank":redis.zrevrank(ranking,product)}, lambda x:tally(x["top"]) and x["rank"] is not None and x["rank"]<5)
def pubsub():
    with redis.pubsub() as subscriber:
        subscriber.subscribe(prefix+"notice")
        subscriber.get_message(timeout=2)
        receivers = redis.publish(prefix+"notice","order-changed")
        result = subscriber.get_message(ignore_subscribe_messages=True,timeout=2)
        return [receivers,result["data"] if result else None]
demo("R10", "AP-NOTIFY", "Nhận tín hiệu đổi trạng thái qua Pub/Sub", "Một bên đăng ký nhận đúng thông báo", pubsub, lambda x:x==[1,"order-changed"])

table="views_by_user_month"
event_args=(probe,month,view_date,probe)
insert_cql=f"INSERT INTO {table} (user_id,bucket,at,event_id,product_code) VALUES (?,?,?,?,?)"
sel_cql=f"SELECT product_code FROM {table} WHERE user_id=? AND bucket=? AND at=? AND event_id=?"
demo("C01", "AP-HISTORY", "Thêm lượt xem mẫu theo partition khách/tháng", "Đọc lại mã hoa vừa ghi", lambda: (cql(insert_cql+" USING TTL 300",event_args+(product,)),cql(sel_cql,event_args))[1], lambda x:x==[{"product_code":product}])
demo("C02", "AP-HISTORY", "Đọc các bước xử lý theo mã đơn", "Có trạng thái Pending và Completed", lambda: cql("SELECT status,at FROM order_events_by_order WHERE order_code=?",("AC-HD-0001",)), lambda x:{"Pending","Completed"} <= {y["status"] for y in x})
demo("C03", "AP-HISTORY", "Sửa dữ liệu lượt xem mẫu trong đúng clustering key", "Mã hoa đổi sang FIXTURE", lambda: (cql(f"UPDATE {table} USING TTL 300 SET product_code=? WHERE user_id=? AND bucket=? AND at=? AND event_id=?",("FIXTURE",)+event_args),cql(sel_cql,event_args))[1], lambda x:x==[{"product_code":"FIXTURE"}])
demo("C04", "AP-HISTORY", "Xóa đúng lượt xem mẫu", "Không còn hàng theo khóa đầy đủ", lambda: (cql(f"DELETE FROM {table} WHERE user_id=? AND bucket=? AND at=? AND event_id=?",event_args),cql(sel_cql,event_args))[1], lambda x:x==[])
demo("C05", "AP-HISTORY", "Đọc năm lượt xem mới nhất theo hoa/ngày", "Có 1 đến 5 lượt giảm dần", lambda: cql("SELECT at,event_id FROM views_by_product_day WHERE product_code=? AND bucket=? LIMIT 5",args), lambda x: 1<=len(x)<=5 and x[0]["at"]>=x[-1]["at"])
demo("C06", "AP-HISTORY", "Lọc lượt xem hoa theo khoảng thời gian trong cùng partition", "Có dữ liệu trong khoảng ngày UTC", lambda: cql("SELECT at FROM views_by_product_day WHERE product_code=? AND bucket=? AND at>=? AND at<? LIMIT 10",args+(view_date.replace(hour=0,minute=0,second=0,microsecond=0),view_date.replace(hour=0,minute=0,second=0,microsecond=0)+timedelta(days=1))), tally)
demo("C07", "AP-HISTORY", "Đọc TTL còn lại của lượt xem gần đây", "TTL dương và tối đa 90 ngày", lambda: cql("SELECT TTL(user_id) AS remaining FROM views_by_product_day WHERE product_code=? AND bucket=? LIMIT 5",args), lambda x:tally(x) and all(0<y["remaining"]<=7776000 for y in x))
demo("C08", "AP-HISTORY", "Prepared statement truy vấn dòng hoạt động theo khách/tháng", "Có dữ liệu hoạt động theo khóa", lambda: cql("SELECT kind,subject FROM activity_by_user_month WHERE user_id=? AND bucket=? LIMIT 8",(buyer,month)), tally)
def lightweight():
    query = insert_cql + " IF NOT EXISTS USING TTL 300"
    prepared = session.prepare(query)
    prepared.consistency_level = ConsistencyLevel.LOCAL_ONE
    prepared.serial_consistency_level = ConsistencyLevel.LOCAL_SERIAL
    return [session.execute(prepared,event_args+(product,)).was_applied for _ in range(2)]
demo("C09", "AP-SYNC", "LWT minh họa chống chèn lại sự kiện mẫu", "Lần đầu áp dụng, lần sau từ chối", lightweight, lambda x:x==[True,False])
def same_partition():
    stmt=session.prepare(insert_cql+" USING TTL 300")
    batch=BatchStatement(batch_type=BatchType.UNLOGGED, consistency_level=ConsistencyLevel.LOCAL_ONE)
    for suffix in ("1","2"):
        batch.add(stmt,(probe,month,view_date,probe+suffix,product))
    session.execute(batch)
    return cql(f"SELECT event_id FROM {table} WHERE user_id=? AND bucket=?",(probe,month))
demo("C10", "AP-HISTORY", "Batch UNLOGGED ghi hai hàng cùng partition mẫu", "Partition có ba hàng gồm sự kiện LWT", same_partition, lambda x:len(x)==3)

demo("N01", "AP-GRAPH", "Tìm nút hoa theo mã", "Một nút đúng mã", lambda:cypher("MATCH (p:Product {code:$code}) RETURN p.code AS code",code=product), lambda x:x==[{"code":product}])
demo("N02", "AP-GRAPH", "Tra nhóm hoa qua IN_CATEGORY", "Hoa thuộc một nhóm học thuật", lambda:cypher("MATCH (:Product {code:$code})-[:IN_CATEGORY]->(c:Category) RETURN c.code AS code",code=product), lambda x:len(x)==1 and x[0]["code"].startswith("AC-"))
demo("N03", "AP-GRAPH", "CREATE nút mẫu trong graph dùng thử", "Một nút mẫu", lambda:cypher("CREATE (f:AcademicQueryFixture {id:$id}) RETURN f.id AS id",id=probe), lambda x:x==[{"id":probe}])
demo("N04", "AP-GRAPH", "SET nhãn trạng thái trưng bày trên nút mẫu", "Nút mẫu đã sẵn sàng", lambda:cypher("MATCH (f:AcademicQueryFixture {id:$id}) SET f.ready=true RETURN f.ready AS ready",id=probe), lambda x:x==[{"ready":True}])
demo("N05", "AP-GRAPH", "MERGE cạnh quan tâm và chạy lại để chống trùng", "Cùng một cạnh xuất hiện một lần", lambda:[cypher("MATCH (f:AcademicQueryFixture {id:$id}),(p:Product {code:$code}) MERGE (f)-[r:ACADEMIC_CHECKED]->(p) RETURN count(r) AS edges",id=probe,code=product)[0]["edges"] for _ in range(2)], lambda x:x==[1,1])
demo("N06", "AP-COPURCHASE", "Duyệt hai bước theo hoa thường mua cùng", "Có gợi ý khác hoa gốc", lambda:cypher("MATCH (:Product {code:$code})<-[:BOUGHT]-(u:User)-[:BOUGHT]->(p:Product) WHERE p.code <> $code RETURN p.code AS code,count(DISTINCT u) AS score ORDER BY score DESC,code LIMIT 5",code=product), tally)
demo("N07", "AP-PERSONAL", "Cá nhân hóa qua VIEWED hoặc BOUGHT và nhóm hoa", "Có sản phẩm liên quan tới sở thích", lambda:cypher("MATCH (:User {id:$id})-[:VIEWED|BOUGHT]->(:Product)-[:IN_CATEGORY]->(:Category)<-[:IN_CATEGORY]-(p:Product) RETURN p.code AS code,count(*) AS score ORDER BY score DESC,code LIMIT 5",id=buyer), tally)
demo("N08", "AP-GRAPH", "Tổng hợp số người mua riêng biệt mỗi hoa", "Có ít nhất năm hoa được mua", lambda:cypher("MATCH (u:User)-[:BOUGHT]->(p:Product) WHERE p.code STARTS WITH 'AC-' RETURN p.code AS code,count(DISTINCT u) AS buyers ORDER BY buyers DESC,code LIMIT 5"), lambda x:len(x)==5)
def plans():
    prof=graph("PROFILE MATCH (p:Product {code:$code}) RETURN p.code",code=product).summary.profile
    explain=graph("EXPLAIN MATCH (p:Product {code:$code}) RETURN p.code",code=product).summary.plan
    return {"profile":prof["operatorType"],"explain":explain["operatorType"],"index_seek":"IndexSeek" in str(explain),"actual_rows":prof["rows"]}
demo("N09", "AP-GRAPH", "PROFILE chạy thật và EXPLAIN kiểm tra tìm nút hoa", "Kế hoạch dùng chỉ mục và có một hàng thực", plans, lambda x:x["index_seek"] and x["actual_rows"]==1)
demo("N10", "AP-GRAPH", "DETACH DELETE xóa nút và cạnh mẫu", "Không còn nút có ID mẫu", lambda: (cypher("MATCH (f:AcademicQueryFixture {id:$id}) DETACH DELETE f",id=probe),cypher("MATCH (f:AcademicQueryFixture {id:$id}) RETURN count(f) AS remaining",id=probe))[1], lambda x:x==[{"remaining":0}])

(OUT/"query-results.json").write_text(json.dumps(records, ensure_ascii=False, indent=2, default=str), encoding="utf-8")
lines=["# Danh mục truy vấn học thuật", "", "Các lệnh ở `database/nosql/queries/academic.py`. Mỗi ID xuất hiện trực tiếp cạnh lệnh. Hồ sơ gốc ở [query-results.json](query-results.json).", "", "| ID | Access pattern | Yêu cầu | Kỳ vọng | Thực tế |", "|---|---|---|---|---|"]
for item in records:
    actual=json.dumps(item["actual"],ensure_ascii=False,default=str).replace("|",r"\|")
    lines.append(f'| {item["id"]} | {item["access_pattern"]} | {item["business"]} | {item["expected"]} | {item["status"]} · {actual[:155]} |')
(OUT/"query-catalog.md").write_text("\n".join(lines)+"\n",encoding="utf-8")

if os.environ.get("FLOWER_BENCHMARK") == "1":
    def measure(name, count, work, prepare=lambda:None):
        for _ in range(10):
            prepare()
            work()
        times=[]
        failed=0
        started=time.perf_counter()
        for _ in range(120):
            prepare()
            at=time.perf_counter_ns()
            try:
                work()
                times.append((time.perf_counter_ns()-at)/1e6)
            except Exception:
                failed+=1
        elapsed=time.perf_counter()-started
        times.sort()
        def percentile(q):
            return round(times[max(0,math.ceil(q*len(times))-1)],4) if times else None
        return dict(workload=name,dataset=count,warmup=10,samples=120,p50=percentile(.5),p95=percentile(.95),
                    p99=percentile(.99),throughput_ops=round(len(times)/elapsed,2),error_rate=failed/120)
    bench=[]
    bench.append(measure("MongoDB indexed",db.products.count_documents({}),lambda:db.products.find_one({"code":product})))
    for scale in [1000,10000]:
        coll=db[f"academic_bench_{scale}"]
        coll.bulk_write([UpdateOne({"_id":i},{"$set":{"sku":f"BENCH-{i}","name":f"Hoa {i}"}},upsert=True) for i in range(scale)])
        coll.create_index("sku")
        term=f"BENCH-{scale-1}"
        bench.append(measure("MongoDB indexed",scale,lambda:coll.find_one({"sku":term})))
        bench.append(measure("MongoDB scan",scale,lambda:coll.find_one({"sku":term},hint=[("$natural",1)])))
        cache_key=prefix+"bench-"+str(scale)
        def cached():
            data=redis.get(cache_key)
            if data is None:
                data=json.dumps(coll.find_one({"sku":term}))
                redis.set(cache_key,data,ex=60)
            return data
        cached()
        bench.append(measure("Redis hit",scale,cached))
        bench.append(measure("Redis miss/refill",scale,cached,lambda:redis.delete(cache_key)))
    cstmt=session.prepare("SELECT at,event_id FROM views_by_product_day WHERE product_code=? AND bucket=? LIMIT 5")
    bench.append(measure("Cassandra partition",1050,lambda:list(session.execute(cstmt,args))))
    bench.append(measure("Neo4j co-purchase",210,lambda:cypher("MATCH (:Product {code:$code})<-[:BOUGHT]-(u:User)-[:BOUGHT]->(p:Product) WHERE p.code <> $code RETURN p.code,count(DISTINCT u) AS score ORDER BY score DESC LIMIT 5",code=product)))
    (OUT/"benchmark.json").write_text(json.dumps(bench,indent=2),encoding="utf-8")
    from matplotlib import pyplot as plt
    plt.figure(figsize=(10,6))
    labels=[f'{row["workload"]} ({row["dataset"]:,})' for row in bench]
    plt.barh(labels,[row["p95"] for row in bench],color="#328375")
    plt.xlabel("p95 latency (ms)")
    plt.title("Flower shop database workload")
    plt.tight_layout()
    plt.savefig(OUT/"benchmark-p95.png",dpi=150)

cluster.shutdown()
driver.close()
raise SystemExit(any(item["status"]!="PASS" for item in records))
