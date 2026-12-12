"""Build the four portable files from the isolated academic seeder's canonical EJSON."""

import argparse
from collections import Counter, defaultdict
from datetime import datetime, timezone
from hashlib import sha256
import json
from pathlib import Path
import re


def digest(value):
    return sha256(value.encode()).hexdigest()


def json_text(value):
    return json.dumps(value, ensure_ascii=False, separators=(",", ":"))


def integer(value):
    return int(next(iter(value.values())) if isinstance(value, dict) else value)


def utc(milliseconds):
    return datetime.fromtimestamp(integer(milliseconds) / 1000, timezone.utc)


def oid(value):
    return {"$oid": digest(value)[:24]}


def cypher_literal(value):
    if isinstance(value, dict):
        return "{" + ",".join(k + ":" + cypher_literal(v) for k, v in value.items()) + "}"
    if isinstance(value, list):
        return "[" + ",".join(map(cypher_literal, value)) + "]"
    return json_text(value)


def cql_value(value):
    return "'" + value.replace("'", "''") + "'" if isinstance(value, str) else str(value)


def write(target, name, value):
    (target / name).write_text(value.rstrip() + "\n", encoding="utf-8", newline="\n")


def build(snapshot, target, root, commit):
    groups = snapshot["groups"]
    orders = groups["orders"]["rows"]
    users = groups["users"]["rows"]
    products = groups["products"]["rows"]
    categories = groups["categories"]["rows"]
    events = groups["nosql_outbox"]["rows"]
    groups["nosql_outbox"]["rows"] = [
        {key: event[key] for key in ("_id", "kind", "data", "at")}
        | {"pending": False, "state": "completed", "done": ["redis", "cassandra", "neo4j"],
           "attempts": {"$numberInt": "0"}}
        for event in events
    ]
    assert len(orders) == 210 and len(products) == 80 and len(users) == 31
    assert all(u["email"] == u["username"] + "@example.test" and "password" not in u for u in users)
    hotline = re.compile(r"(?:📞[ \t]*)?Hotline:[ \t]*(?:\+84|0)(?:[ .-]?\d){9}[ \t]*(?:<br\s*/?>)?",
                         flags=re.IGNORECASE)
    for product in products:
        if isinstance(product.get("description"), str):
            product["description"] = hotline.sub("", product["description"])

    def rows(name):
        return groups.setdefault(name, {"options": {}, "indexes": [], "rows": []})["rows"]

    first = next(o for o in orders if o["order_code"] == "AC-HD-0001")
    assert first["status"] == "Completed"
    voucher = next(v for v in rows("vouchers") if v["code"] == "HOATUOI2026")
    discount = integer(voucher["value"])
    first.update(voucher_code=voucher["code"], voucher_reserved=True,
                 discount_amount={"$numberInt": str(discount)},
                 total_amount={"$numberInt": str(integer(first["subtotal_amount"]) - discount)})
    buyer = first["user_id"]["$oid"]
    voucher["used"] = {"$numberInt": "1"}
    rows("voucher_customers").append({"_id": digest(voucher["code"] + "\0" + buyer),
                                     "code": voucher["code"], "customer": buyer, "used": {"$numberInt": "1"}})

    wishlist = []
    for user, product in zip(users[:5], products[1:6]):
        identifier = user["_id"]["$oid"]
        code = product["code"]
        key = digest(identifier + "\0" + code)
        rows("wishlists").append({"_id": oid("wishlist:" + key), "user_id": identifier, "product_code": code,
                                  "created_at": user["created_at"], "updated_at": user["created_at"]})
        rows("wishlist_projections").append({"_id": key, "user": identifier, "product": code,
                                              "active": True, "revision": {"$numberInt": "1"}})
        wishlist.append({"key": key, "user": identifier, "product": code, "revision": 1})
    rows("carts").append({"_id": oid("cart:" + buyer), "user_id": buyer, "items": [],
                          "created_at": first["created_at"], "updated_at": first["created_at"]})

    target.mkdir(parents=True, exist_ok=True)
    payload = json_text(groups)
    mongo = f"""// Generated academic fixture. No account passwords or pending outbox records.
const target = db.getSiblingDB('shop_hoatuoi_nosql_academic');
if (process.env.NOSQL_HANDOFF_IMPORT !== 'academic-clean' || db.getName() !== target.getName())
  throw Error('Select the academic database explicitly and require NOSQL_HANDOFF_IMPORT=academic-clean.');
const groups = EJSON.parse({json_text(payload)}, {{relaxed: false}});
if (target.getCollectionInfos().length)
  throw Error('The MongoDB target must be empty. Existing collections were left untouched.');
for (const [name, group] of Object.entries(groups)) {{
  target.createCollection(name, group.options);
  const collection = target.getCollection(name);
  for (const index of group.indexes) {{
    const {{ key, v, ns, weights, ...options }} = index;
    if (weights) {{
      const textKeys = Object.fromEntries(Object.keys(weights).map(field => [field, 'text']));
      collection.createIndex(textKeys, {{...options, weights}});
    }} else {{
      collection.createIndex(key, options);
    }}
  }}
  if (group.rows.length) collection.insertMany(group.rows);
}}
print('MongoDB academic fixture imported.');
"""
    write(target, "01_MongoDB_Data.js", mongo)

    cql = [(root / "database/nosql/bridge/schema.cql").read_text(encoding="utf-8").rstrip()]
    cql_counts = Counter()

    def insert(table, columns, values, ttl=None):
        row = ",".join(map(cql_value, values))
        suffix = f" USING TTL {ttl}" if ttl else ""
        cql.append(f"INSERT INTO flower_analytics.{table} ({columns}) VALUES ({row}){suffix};")
        cql_counts[table] += 1

    prefix = "flower:academic:"
    redis_lines = []
    redis_keys = {}
    ranks = defaultdict(Counter)
    rank_orders = defaultdict(set)
    view_counts = Counter()
    views = defaultdict(list)
    view_day = defaultdict(list)
    view_user = defaultdict(list)
    lines = []
    bought = set()
    timeline = Counter()
    view_edges = set()
    latest = max(utc(e["at"]) for e in events)
    ttl90 = 90 * 86400

    def redis(command, family, *args, ttl=None):
        key = prefix + family
        redis_lines.append(" ".join(map(str, (command, key, *args))))
        redis_keys[key] = {"SET": "string", "HSET": "hash", "RPUSH": "list", "SADD": "set", "ZADD": "zset"}[command]
        if ttl:
            redis_lines.append(f"EXPIRE {key} {ttl}")

    for event in sorted(events, key=lambda e: (integer(e["at"]), e["_id"])):
        at = utc(event["at"])
        stamp = at.isoformat(timespec="milliseconds")
        day, month = at.strftime("%Y-%m-%d"), at.strftime("%Y-%m")
        data, identifier, kind = event["data"], event["_id"], event["kind"]
        user = data["user"]
        order, product = data.get("order"), data.get("product")
        if order:
            timeline[order] += 1
            insert("order_events_by_order", "order_code,at,event_id,kind,status",
                   (order, stamp, identifier, kind, data["status"]))
            if data["status"] == "Completed":
                for item in data["items"]:
                    code, qty = item["code"], integer(item["quantity"])
                    insert("sales_events_by_day", "bucket,order_code,product_code,quantity", (day, order, code, qty))
                    for bucket in (at.strftime("%Y%m%d"), "month:" + at.strftime("%Y%m")):
                        ranks[bucket][code] += qty
                        rank_orders[bucket].add(order)
        else:
            insert("views_by_user_month", "user_id,bucket,at,event_id,product_code",
                   (user, month, stamp, identifier, product), ttl90)
            insert("views_by_product_day", "product_code,bucket,at,event_id,user_id",
                   (product, day, stamp, identifier, user), ttl90)
            view_counts[product] += 1
            views[product].append(identifier)
            view_day[(at.strftime("%Y%m%d"), product)].append(identifier)
            view_user[user].append(product)
            view_edges.add((user, product))
        insert("activity_by_user_month", "user_id,bucket,at,event_id,kind,subject",
               (user, month, stamp, identifier, kind, order or product), ttl90)

    stamp = latest.isoformat(timespec="milliseconds")
    day, month = latest.strftime("%Y-%m-%d"), latest.strftime("%Y-%m")
    audit_id = "academic:audit:login"
    audit = ("LOGIN", "auth", "SUCCESS")
    insert("audit_by_user_month", "user_id,bucket,at,event_id,action,subject,outcome",
           (buyer, month, stamp, audit_id, *audit), ttl90 * 2)
    insert("audit_by_day", "bucket,at,event_id,user_id,action,subject,outcome",
           (day, stamp, audit_id, buyer, *audit), ttl90 * 2)
    insert("audit_action_by_day", "bucket,action,at,event_id,user_id,subject,outcome",
           (day, audit[0], stamp, audit_id, buyer, *audit[1:]), ttl90 * 2)
    insert("audit_action_by_user_month", "user_id,bucket,action,at,event_id,subject,outcome",
           (buyer, month, audit[0], stamp, audit_id, *audit[1:]), ttl90 * 2)
    for term in ("hoa", "hồng", "lan"):
        matches = sum(term in product["name"].casefold() for product in products)
        insert("search_log_by_day", "bucket,at,event_id,term,matches",
               (day, stamp, "academic:search:" + digest(term)[:10], term, matches), ttl90)
    write(target, "03_Cassandra_Data.cql", "\n".join(cql))

    for code, count in sorted(view_counts.items()):
        redis("SET", "views:product:" + code, count)
        redis("SADD", "view-events:" + code, *views[code], ttl=ttl90)
    for (bucket, code), ids in sorted(view_day.items()):
        redis("SADD", f"view-seen:{bucket}:{code}", *ids, ttl=ttl90)
    for user, codes in sorted(view_user.items()):
        redis("RPUSH", "recent:" + user, *list(dict.fromkeys(reversed(codes)))[:10], ttl=30 * 86400)
    for bucket, scores in sorted(ranks.items()):
        redis("ZADD", "bestseller:" + bucket, *(x for c, q in sorted(scores.items()) for x in (q, c)), ttl=ttl90)
        redis("SADD", "bestseller-events:" + bucket, *sorted(rank_orders[bucket]), ttl=ttl90)
    redis("HSET", "metrics:cache", "catalog_hit", 0, "catalog_miss", 0)
    write(target, "02_Redis_Data.redis", "\n".join(redis_lines))

    graph = [(root / "database/nosql/bridge/constraints.cypher").read_text(encoding="utf-8").strip()]

    def cypher(data, action):
        for offset in range(0, len(data), 100):
            graph.append("UNWIND " + cypher_literal(data[offset:offset + 100]) + " AS row\n" + action + ";")

    cypher([u["_id"]["$oid"] for u in users], "MERGE (:User {id:row})")
    cypher([c["code"] for c in categories], "MERGE (:Category {code:row})")
    cypher([dict(code=p["code"], category=p["category"]["code"], enabled=p["is_selling"]) for p in products],
           "MERGE (p:Product {code:row.code}) SET p.is_selling=row.enabled\n"
           "MERGE (c:Category {code:row.category}) MERGE (p)-[:IN_CATEGORY]->(c)")
    status_rank = {"Pending": 0, "Processing": 1, "Shipped": 2, "Completed": 3, "Cancelled": 4}
    cypher([dict(code=o["order_code"], user=o["user_id"]["$oid"], status=o["status"],
                 revision=status_rank[o["status"]]) for o in orders],
           "MERGE (o:PurchaseOrder {code:row.code}) SET o.status=row.status, o.revision=row.revision\nWITH row,o\n"
           "MATCH (u:User {id:row.user}) MERGE (u)-[:PLACED]->(o)")
    for o in orders:
        if o["status"] == "Cancelled":
            continue
        for item in o["items"]:
            code = item["product_code"]
            lines.append(dict(order=o["order_code"], code=code, qty=integer(item["quantity"])))
            bought.add((o["user_id"]["$oid"], code))
    cypher(lines, "MATCH (o:PurchaseOrder {code:row.order}), (p:Product {code:row.code})\n"
                  "MERGE (o)-[r:CONTAINS]->(p) SET r.quantity=row.qty")
    for name, edges in (("BOUGHT", bought), ("VIEWED", view_edges)):
        cypher([dict(user=u, code=p) for u, p in sorted(edges)],
               "MATCH (u:User {id:row.user}), (p:Product {code:row.code})\n"
               "MERGE (u)-[:" + name + "]->(p)")
    cypher(wishlist, "MERGE (w:WishlistProjection {key:row.key}) SET w.revision=row.revision\nWITH row\n"
                     "MATCH (u:User {id:row.user}), (p:Product {code:row.product}) MERGE (u)-[:WISHLISTED]->(p)")
    write(target, "04_Neo4j_Data.cypher", "\n".join(graph))

    manifest = {
        "dataset_version": "academic-2026-12-12.1", "source_commit": commit,
        "schema_version": 1, "exported_at_utc": datetime.now(timezone.utc).isoformat(),
        "versions": {"MongoDB": snapshot["mongoVersion"], "Redis": "7.4.12", "Cassandra": "4.1.12", "Neo4j": "5.26.35"},
        "timezone": "UTC", "view_day": day, "rank_days": sorted(k for k in ranks if k.isdigit()),
        "mongo": {k: len(v["rows"]) for k, v in groups.items()}, "redis": dict(Counter(redis_keys.values())),
        "cassandra": dict(cql_counts),
        "neo4j": {"nodes": {"User": len(users), "Product": len(products), "Category": len(categories),
                            "PurchaseOrder": len(orders), "WishlistProjection": len(wishlist)},
                  "relationships": {"PLACED": len(orders), "IN_CATEGORY": len(products),
                                    "CONTAINS": len(lines), "VIEWED": len(view_edges),
                                    "BOUGHT": len(bought), "WISHLISTED": len(wishlist)}},
        "sample_order": first["order_code"], "sample_user": buyer, "timeline_rows": timeline[first["order_code"]],
        "ranking": {period: dict(scores) for period, scores in ranks.items()},
        "limits": ["Synthetic users only. Demo passwords are assigned per installation.",
                   "Synthetic event history is archived as completed for analytics. No active sessions, OTP, voucher reservations, transient cache or pending outbox.",
                   "Redis and Cassandra retention starts at import for the portable classroom snapshot.",
                   "Sample catalog hotline lines are excluded from exported product descriptions."],
        "files": {},
    }
    for path in sorted(target.glob("0[1-4]_*")):
        content = path.read_bytes()
        manifest["files"][path.name] = {"bytes": len(content), "sha256": sha256(content).hexdigest()}
    write(target, "DATASET_MANIFEST.json", json.dumps(manifest, ensure_ascii=False, indent=2))
    write(target, "SHA256SUMS.txt", "\n".join(f"{m['sha256']}  {n}" for n, m in manifest["files"].items()))


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("snapshot", type=Path)
    parser.add_argument("commit")
    arguments = parser.parse_args()
    repository = Path(__file__).resolve().parents[2]
    seed = json.loads(arguments.snapshot.read_text(encoding="utf-8"))
    build(seed, repository / "database/handoff", repository, arguments.commit)
