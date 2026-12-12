import hmac
import base64
from collections import Counter
import json
import logging
import os
import threading
from datetime import datetime, timedelta, timezone
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

from cassandra import ConsistencyLevel
from cassandra.query import BatchStatement, BatchType
from cassandra.auth import PlainTextAuthProvider
from cassandra.cluster import Cluster, NoHostAvailable
from cassandra.policies import DCAwareRoundRobinPolicy, ExponentialReconnectionPolicy
from neo4j import GraphDatabase, Query

logging.basicConfig(level=logging.INFO)
TOKEN = os.environ["BRIDGE_TOKEN"]
HERE = Path(__file__).parent
LOCK = threading.Lock()
SESSION = None
PREPARED = {}
GRAPH = GraphDatabase.driver(
    "bolt://neo4j:7687", auth=("neo4j", os.environ["NEO4J_PASSWORD"]),
    connection_timeout=2, connection_acquisition_timeout=3,
)
RETENTION = 90 * 86400

CQL = {
    "health": "SELECT release_version FROM system.local",
    "user_view": "INSERT INTO views_by_user_month (user_id,bucket,at,event_id,product_code) VALUES (?,?,?,?,?) USING TTL ?",
    "product_view": "INSERT INTO views_by_product_day (product_code,bucket,at,event_id,user_id) VALUES (?,?,?,?,?) USING TTL ?",
    "activity": "INSERT INTO activity_by_user_month (user_id,bucket,at,event_id,kind,subject) VALUES (?,?,?,?,?,?) USING TTL ?",
    "order": "INSERT INTO order_events_by_order (order_code,at,event_id,kind,status) VALUES (?,?,?,?,?)",
    "by_user": "SELECT at,event_id,kind,subject FROM activity_by_user_month WHERE user_id=? AND bucket=? LIMIT 25",
    "by_product": "SELECT at,user_id FROM views_by_product_day WHERE product_code=? AND bucket=? LIMIT 25",
    "by_order": "SELECT at,event_id,kind,status FROM order_events_by_order WHERE order_code=? LIMIT 25",
    "audit_user": "INSERT INTO audit_by_user_month (user_id,bucket,at,event_id,action,subject,outcome) VALUES (?,?,?,?,?,?,?) USING TTL ?",
    "audit_day": "INSERT INTO audit_by_day (bucket,at,event_id,user_id,action,subject,outcome) VALUES (?,?,?,?,?,?,?) USING TTL ?",
    "audit_action_user": "INSERT INTO audit_action_by_user_month (user_id,bucket,action,at,event_id,subject,outcome) VALUES (?,?,?,?,?,?,?) USING TTL ?",
    "audit_action_day": "INSERT INTO audit_action_by_day (bucket,action,at,event_id,user_id,subject,outcome) VALUES (?,?,?,?,?,?,?) USING TTL ?",
    "audit_read_user": "SELECT at,user_id,action,subject,outcome FROM audit_by_user_month WHERE user_id=? AND bucket=?",
    "audit_read_day": "SELECT at,user_id,action,subject,outcome FROM audit_by_day WHERE bucket=?",
    "audit_read_action_user": "SELECT at,user_id,action,subject,outcome FROM audit_action_by_user_month WHERE user_id=? AND bucket=? AND action=?",
    "audit_read_action_day": "SELECT at,user_id,action,subject,outcome FROM audit_action_by_day WHERE bucket=? AND action=?",
    "search_write": "INSERT INTO search_log_by_day (bucket,at,event_id,term,matches) VALUES (?,?,?,?,?) USING TTL ?",
    "search_read": "SELECT term FROM search_log_by_day WHERE bucket=?",
    "sales_write": "INSERT INTO sales_events_by_day (bucket,order_code,product_code,quantity) VALUES (?,?,?,?)",
    "sales_read": "SELECT product_code,quantity FROM sales_events_by_day WHERE bucket=?",
}
for name in ("audit_read_user", "audit_read_action_user"):
    CQL[name + "_slice"] = CQL[name] + " AND at>=? AND at<?"


def cassandra():
    global SESSION
    with LOCK:
        if SESSION is None:
            username = os.environ.get("CASSANDRA_USERNAME")
            auth = PlainTextAuthProvider(username, os.environ["CASSANDRA_PASSWORD"]) if username else None
            cluster = Cluster(
                ["cassandra"], connect_timeout=3, reconnection_policy=ExponentialReconnectionPolicy(1, 5),
                load_balancing_policy=DCAwareRoundRobinPolicy(local_dc="datacenter1"),
                auth_provider=auth,
            )
            try:
                session = cluster.connect()
                session.default_timeout = 4
                if not auth:
                    for statement in (HERE / "schema.cql").read_text().split(";"):
                        if statement.strip():
                            session.execute(statement)
                session.set_keyspace("flower_analytics")
                for name, statement in CQL.items():
                    prepared = session.prepare(statement)
                    prepared.consistency_level = ConsistencyLevel.LOCAL_ONE
                    PREPARED[name] = prepared
            except Exception:
                cluster.shutdown()
                raise
            SESSION = session
    return SESSION


def execute(name, *params):
    global SESSION
    session = cassandra()
    try:
        return session.execute(PREPARED[name], params)
    except NoHostAvailable:
        with LOCK:
            if SESSION is session:
                SESSION = None
                session.cluster.shutdown()
        raise


def write_history(event):
    at = datetime.fromtimestamp(event["at"] / 1000, timezone.utc)
    kind = event["kind"]
    event_id = event["id"]
    user = event.get("user")
    product = event.get("product")
    order = event.get("order")
    ttl = RETENTION - int((datetime.now(timezone.utc) - at).total_seconds())
    month = at.strftime("%Y-%m")
    day = at.strftime("%Y-%m-%d")
    if kind == "audit.recorded":
        expires = int(event["retention"]) - int((datetime.now(timezone.utc) - at).total_seconds())
        if expires > 0:
            values = (event["action"], event["subject"], event["outcome"], expires)
            session = cassandra()
            batch = BatchStatement(batch_type=BatchType.LOGGED, consistency_level=ConsistencyLevel.LOCAL_ONE)
            batch.add(PREPARED["audit_user"], (user, month, at, event_id, *values))
            batch.add(PREPARED["audit_day"], (day, at, event_id, user, *values))
            batch.add(PREPARED["audit_action_user"], (user, month, event["action"], at, event_id, *values[1:]))
            batch.add(PREPARED["audit_action_day"], (day, event["action"], at, event_id, user, *values[1:]))
            session.execute(batch)
        return
    if kind == "search.recorded":
        if ttl > 0:
            execute("search_write", day, at, event_id, event["term"], event["matches"], ttl)
        return
    if order:
        execute("order", order, at, event_id, kind, event["status"])
        if event["status"] == "Completed":
            for item in event.get("items", []):
                execute("sales_write", day, order, item["code"], item["quantity"])
    if ttl <= 0:
        return
    if kind == "product.viewed":
        execute("product_view", product, at.strftime("%Y-%m-%d"), at, event_id, user, ttl)
        if user:
            execute("user_view", user, month, at, event_id, product, ttl)
    if user:
        execute("activity", user, month, at, event_id, kind, order or product or "", ttl)


def audit_page(data):
    query = PREPARED
    session = cassandra()
    prefix = "audit_read_action" if data.get("action") else "audit_read"
    user = data.get("user")
    name = prefix + ("_user" if user else "_day")
    values = (user, data["bucket"]) if user else (data["bucket"],)
    if data.get("action"):
        values += (data["action"],)
    if user and data.get("day"):
        start = datetime.strptime(data["day"], "%Y-%m-%d").replace(tzinfo=timezone.utc)
        values += (start, start + timedelta(days=1))
        name += "_slice"
    statement = query[name].bind(values)
    statement.fetch_size = 50
    paging = base64.b64decode(data["paging"], validate=True) if data.get("paging") else None
    result = session.execute(statement, paging_state=paging)
    rows = [row._asdict() for row in result.current_rows]
    return {"rows": rows, "paging": base64.b64encode(result.paging_state).decode() if result.has_more_pages else None}


def graph(statement, params=None, timeout=3):
    with GRAPH.session(database="neo4j") as session:
        return [record.data() for record in session.run(Query(statement, timeout=timeout), params or {})]


CATALOG = """
UNWIND $products AS product
MERGE (p:Product {code:product.code})
SET p.is_selling=coalesce(product.selling,true)
WITH p,product.category AS category
OPTIONAL MATCH (p)-[r:IN_CATEGORY]->(previous:Category)
WHERE previous.code <> category OR category IS NULL
DELETE r
WITH DISTINCT p,category
FOREACH (_ IN CASE WHEN category IS NULL THEN [] ELSE [1] END |
  MERGE (c:Category {code:category})
  MERGE (p)-[:IN_CATEGORY]->(c))
"""
RECOMMEND = """
CALL () {
  MATCH (p:Product {code:$code})<-[:BOUGHT]-(u:User)-[:BOUGHT]->(other:Product)
  RETURN other, 100 + count(DISTINCT u) AS score
  UNION ALL
  MATCH (:Product {code:$code})-[:IN_CATEGORY]->(:Category)<-[:IN_CATEGORY]-(other:Product)
  RETURN other, 1 AS score
  UNION ALL
  MATCH (:User {id:$user})-[:VIEWED|BOUGHT]->(:Product)-[:IN_CATEGORY]->(:Category)<-[:IN_CATEGORY]-(other:Product)
  RETURN other, 10 + count(*) AS score
}
WITH other, sum(score) AS score
WHERE other.code <> $code
RETURN other.code AS code ORDER BY score DESC, code ASC LIMIT 40
"""


def graph_write(data):
    with GRAPH.session(database="neo4j") as session:
        with session.begin_transaction(timeout=4) as tx:
            products = data.get("products", [])
            present = [product for product in products if product["exists"]]
            removed = [product["code"] for product in products if not product["exists"]]
            if present:
                tx.run(CATALOG, products=present).consume()
            if removed:
                tx.run("UNWIND $codes AS code MATCH (p:Product {code:code}) DETACH DELETE p", codes=removed).consume()
            if data.get("user"):
                tx.run("MERGE (:User {id:$user})", user=data["user"]).consume()
                for kind, codes in (("VIEWED", data.get("viewed", [])), ("BOUGHT", data.get("bought", []))):
                    tx.run(f"""
                        MATCH (u:User {{id:$user}})
                        UNWIND $codes AS code
                        MATCH (p:Product {{code:code}})
                        MERGE (u)-[:{kind}]->(p)
                    """, user=data["user"], codes=codes).consume()
            tx.commit()


def graph_order(data):
    graph("""
MERGE (o:PurchaseOrder {code:$order})
SET o.guard = coalesce(o.guard, 0) + 1
WITH o
WHERE coalesce(o.revision, -1) <= $revision
SET o.revision=$revision, o.status=$status
WITH o
OPTIONAL MATCH (o)-[old:CONTAINS]->(:Product)
DELETE old
WITH DISTINCT o
MERGE (u:User {id:$user})
MERGE (u)-[:PLACED]->(o)
WITH o
UNWIND $items AS item
MERGE (p:Product {code:item.code})
MERGE (o)-[line:CONTAINS]->(p)
SET line.quantity=item.quantity
""", data)


def graph_wishlist(data):
    graph("""
MERGE (w:WishlistProjection {key:$key})
SET w.guard=coalesce(w.guard,0)+1
WITH w
WHERE coalesce(w.revision,-1) <= $revision
SET w.revision=$revision
MERGE (u:User {id:$user})
WITH u
OPTIONAL MATCH (u)-[r:WISHLISTED]->(:Product {code:$product})
DELETE r
WITH DISTINCT u
FOREACH (_ IN CASE WHEN $active THEN [1] ELSE [] END |
  MERGE (p:Product {code:$product})
  MERGE (u)-[:WISHLISTED]->(p))
""", data)


def dispatch(action, data):
    if action == "cassandra.health":
        row = execute("health").one()
        return {"version": row.release_version}
    if action == "cassandra.event":
        write_history(data)
        return {}
    if action == "cassandra.activity":
        return [row._asdict() for row in execute("by_user", data["user"], data["bucket"])]
    if action == "cassandra.product-views":
        return [row._asdict() for row in execute("by_product", data["product"], data["bucket"])]
    if action == "cassandra.order":
        return [row._asdict() for row in execute("by_order", data["order"])]
    if action == "cassandra.audit":
        return audit_page(data)
    if action == "cassandra.statistics":
        terms = Counter()
        sales = {}
        end = datetime.strptime(data["day"], "%Y-%m-%d")
        for offset in range(6, -1, -1):
            day = (end - timedelta(days=offset)).strftime("%Y-%m-%d")
            terms.update(row.term for row in execute("search_read", day))
            counts = Counter()
            for row in execute("sales_read", day):
                counts[row.product_code] += row.quantity
            sales[day] = {"units": sum(counts.values()), "products": dict(counts)}
        return {"terms": dict(terms.most_common(10)), "sales": sales}
    if action == "neo4j.health":
        return graph("CALL dbms.components() YIELD versions RETURN versions[0] AS version")[0]
    if action == "neo4j.init":
        for statement in (HERE / "constraints.cypher").read_text().split(";"):
            if statement.strip():
                graph(statement, timeout=15)
        return {}
    if action == "neo4j.category":
        if data.get("category"):
            graph("MERGE (c:Category {code:$code}) SET c += $category", data)
        else:
            graph("MATCH (c:Category {code:$code}) WHERE NOT (c)--() DELETE c", data)
        return {}
    if action == "neo4j.identities":
        graph("UNWIND $codes AS code MERGE (:Category {code:code})", {"codes": data.get("categories", [])})
        graph("UNWIND $ids AS id MERGE (:User {id:id})", {"ids": data.get("users", [])})
        return {}
    if action == "neo4j.write":
        graph_write(data)
        return {}
    if action == "neo4j.recommend":
        return graph(RECOMMEND, data)
    if action == "neo4j.order":
        graph_order(data)
        return {}
    if action == "neo4j.wishlist":
        graph_wishlist(data)
        return {}
    if action == "neo4j.co-purchase":
        return graph("""
MATCH (:Product {code:$code})<-[:CONTAINS]-(o:PurchaseOrder)-[:CONTAINS]->(other:Product)
WHERE o.status <> 'Cancelled' AND other.code <> $code AND coalesce(other.is_selling, true)
RETURN other.code AS code, count(DISTINCT o) AS score ORDER BY score DESC, code LIMIT 40
""", data, timeout=0.4)
    if action == "neo4j.personal":
        return graph("""
MATCH (u:User {id:$user})-[:WISHLISTED|BOUGHT]->(:Product)-[:IN_CATEGORY]->(:Category)<-[:IN_CATEGORY]-(other:Product)
WHERE other.code <> $code AND coalesce(other.is_selling, true) AND NOT (u)-[:BOUGHT]->(other)
RETURN other.code AS code, count(*) AS score ORDER BY score DESC, code LIMIT 40
""", data, timeout=0.4)
    raise ValueError("Unknown action")


class Handler(BaseHTTPRequestHandler):
    def respond(self, status, payload):
        body = json.dumps(payload, default=lambda dt: dt.replace(tzinfo=timezone.utc).isoformat()).encode()
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def do_POST(self):
        if self.path != "/query" or not hmac.compare_digest(
            self.headers.get("Authorization", "").encode(), ("Bearer " + TOKEN).encode()
        ):
            self.respond(403, {"error": "Forbidden"})
            return
        action = "unknown"
        try:
            size = int(self.headers.get("Content-Length", "0"))
            if not 0 < size <= 131072:
                self.respond(400, {"error": "Invalid request size"})
                return
            request = json.loads(self.rfile.read(size))
            action = request["action"]
            self.respond(200, {"data": dispatch(action, request["data"])})
        except Exception as error:
            logging.warning("Operation %s failed (%s, %s)", action, type(error).__name__, getattr(error, "code", "no code"))
            self.respond(503, {"error": "Database operation failed"})


if __name__ == "__main__":
    ThreadingHTTPServer(("0.0.0.0", 8080), Handler).serve_forever()
