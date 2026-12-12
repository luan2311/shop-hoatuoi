// Dán từng bài. Các bài ghi chỉ dành cho môi trường QA cô lập.

// M01 PASS
// Kết nối database shop_hoatuoi_nosql_academic
print(JSON.stringify(db.products.findOne({code:"AC-PVN297"},{_id:0,code:1,name:1})));

// M02 PASS
// Kết nối database shop_hoatuoi_nosql_academic
print(JSON.stringify(db.products.find({stock:{$gt:0}},{_id:0,code:1,price:1}).sort({price:1,code:1}).skip(5).limit(5).toArray()));

// M03 PASS
// Kết nối database shop_hoatuoi_nosql_academic
print(JSON.stringify(db.orders.find({items:{$elemMatch:{product_code:"AC-PVN297",quantity:{$gte:2}}}},{_id:0,order_code:1}).limit(4).toArray()));

// M04 PASS
// // Kết nối database nosql_practice_fixture
// print(JSON.stringify((() => {db.fixture.insertOne({code:"PRACTICE_RUN",stock:9}); return db.fixture.findOne({code:"PRACTICE_RUN"},{_id:0});})()));

// M05 PASS
// // Kết nối database nosql_practice_fixture
// print(JSON.stringify(db.fixture.findOneAndUpdate({code:"PRACTICE_RUN"},{$set:{price:120000}},{projection:{_id:0},returnDocument:"after"})));

// M06 PASS
// Kết nối database shop_hoatuoi_nosql_academic
print(JSON.stringify(db.orders.aggregate([{$match:{status:"Completed"}},{$group:{_id:{$dateToString:{format:"%Y-%m",date:"$order_date",timezone:"UTC"}},revenue:{$sum:"$total_amount"}}},{$sort:{_id:1}}]).toArray()));

// M07 PASS
// Kết nối database shop_hoatuoi_nosql_academic
print(JSON.stringify(db.orders.aggregate([{$match:{status:"Completed"}},{$unwind:"$items"},{$group:{_id:"$items.product_code",units:{$sum:"$items.quantity"}}},{$sort:{units:-1,_id:1}},{$limit:5}]).toArray()));

// M08 PASS
// // Kết nối database nosql_practice_fixture
// print(JSON.stringify([4,6].map(q => db.fixture.updateOne({code:"PRACTICE_RUN",stock:{$gte:q}},{$inc:{stock:-q}}).modifiedCount)));

// M09 PASS
// Kết nối database shop_hoatuoi_nosql_academic
print(JSON.stringify((() => {const p=db.products.find({code:"AC-PVN297"}).explain("executionStats"); return {docs:p.executionStats.totalDocsExamined,plan:p.queryPlanner.winningPlan};})()));

// M10 PASS
// // Kết nối database nosql_practice_fixture
// print(JSON.stringify([db.fixture.deleteOne({code:"PRACTICE_RUN"}).deletedCount,db.fixture.countDocuments({code:"PRACTICE_RUN"})]));
