// Dán từng bài. Các bài ghi chỉ dành cho môi trường QA cô lập.

// N01 PASS
MATCH (p:Product {code:'AC-PVN297'}) RETURN p.code AS code;

// N02 PASS
MATCH (:Product {code:'AC-PVN297'})-[:IN_CATEGORY]->(c:Category) RETURN c.code AS code;

// N03 PASS
// CREATE (f:AcademicQueryFixture {id:'PRACTICE_RUN'}) RETURN f.id AS id;

// N04 PASS
// MATCH (f:AcademicQueryFixture {id:'PRACTICE_RUN'}) SET f.ready=true RETURN f.ready AS ready;

// N05 PASS
// MATCH (f:AcademicQueryFixture {id:'PRACTICE_RUN'}), (p:Product {code:'AC-PVN297'})
// MERGE (f)-[r:ACADEMIC_CHECKED]->(p) RETURN count(r) AS edges;
// MATCH (f:AcademicQueryFixture {id:'PRACTICE_RUN'}), (p:Product {code:'AC-PVN297'})
// MERGE (f)-[r:ACADEMIC_CHECKED]->(p) RETURN count(r) AS edges;

// N06 PASS
MATCH (:Product {code:'AC-PVN297'})<-[:BOUGHT]-(u:User)-[:BOUGHT]->(p:Product)
WHERE p.code <> 'AC-PVN297' RETURN p.code AS code, count(DISTINCT u) AS score ORDER BY score DESC, code LIMIT 5;

// N07 PASS
MATCH (:User {id:'4804f9b02ab4a6e87c5e5558'})-[:VIEWED|BOUGHT]->(:Product)-[:IN_CATEGORY]->(:Category)<-[:IN_CATEGORY]-(p:Product)
RETURN p.code AS code, count(*) AS score ORDER BY score DESC, code LIMIT 5;

// N08 PASS
MATCH (u:User)-[:BOUGHT]->(p:Product) WHERE p.code STARTS WITH 'AC-'
RETURN p.code AS code, count(DISTINCT u) AS buyers ORDER BY buyers DESC, code LIMIT 5;

// N09 PASS
PROFILE MATCH (p:Product {code:'AC-PVN297'}) RETURN p.code;
EXPLAIN MATCH (p:Product {code:'AC-PVN297'}) RETURN p.code;

// N10 PASS
// MATCH (f:AcademicQueryFixture {id:'PRACTICE_RUN'}) DETACH DELETE f;
// MATCH (f:AcademicQueryFixture {id:'PRACTICE_RUN'}) RETURN count(f) AS remaining;
