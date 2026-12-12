// Creates and updates a dedicated fixture. Never apply it to business identifiers.
MERGE (u:User {id:'demo-analyst'})
MERGE (c:Category {code:'DEMO-GRAPH'})
MERGE (a:Product {code:'DEMO-GRAPH-A'})
MERGE (b:Product {code:'DEMO-GRAPH-B'})
MERGE (a)-[:IN_CATEGORY]->(c)
MERGE (b)-[:IN_CATEGORY]->(c)
MERGE (u)-[:VIEWED]->(a)
MERGE (u)-[:BOUGHT]->(a)
MERGE (u)-[:BOUGHT]->(b);
MATCH (p:Product {code:'DEMO-GRAPH-A'}) SET p.demo=true RETURN p;
MATCH (:Product {code:'DEMO-GRAPH-A'})<-[:BOUGHT]-(:User)-[:BOUGHT]->(p:Product)
WHERE p.code <> 'DEMO-GRAPH-A' RETURN DISTINCT p.code;
MATCH (:User {id:'demo-analyst'})-[r:VIEWED]->(:Product {code:'DEMO-GRAPH-A'}) DELETE r;
