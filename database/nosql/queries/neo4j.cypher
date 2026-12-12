// Read demos. Replace TIEN-DEMO-01 and demo-analyst with actual identifiers.
SHOW CONSTRAINTS;
MATCH (p:Product {code:'TIEN-DEMO-01'}) RETURN p.code;
MATCH (p:Product {code:'TIEN-DEMO-01'})-[:IN_CATEGORY]->(c:Category) RETURN c.code;
MATCH (:Product {code:'TIEN-DEMO-01'})<-[:BOUGHT]-(u:User)-[:BOUGHT]->(p:Product)
WHERE p.code <> 'TIEN-DEMO-01' RETURN p.code, count(DISTINCT u) AS buyers ORDER BY buyers DESC,p.code;
MATCH (:User {id:'demo-analyst'})-[:VIEWED|BOUGHT]->(:Product)-[:IN_CATEGORY]->(:Category)<-[:IN_CATEGORY]-(p:Product)
RETURN p.code, count(*) AS signals ORDER BY signals DESC,p.code LIMIT 10;
EXPLAIN MATCH (:Product {code:'TIEN-DEMO-01'})-[:IN_CATEGORY]->(:Category)<-[:IN_CATEGORY]-(p:Product)
WHERE p.code <> 'TIEN-DEMO-01' RETURN DISTINCT p.code ORDER BY p.code LIMIT 4;
PROFILE MATCH (p:Product {code:'TIEN-DEMO-01'}) RETURN p.code;
