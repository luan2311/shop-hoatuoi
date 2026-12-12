// Run against the isolated demo database. Set PRODUCT_CODE in the shell if needed.
const code = process.env.PRODUCT_CODE || 'TIEN-DEMO-01';
print('B1 products by code'); printjson(db.products.findOne({code}, {_id:0, code:1, name:1, price:1, stock:1}));
print('B2 product indexes'); printjson(db.products.getIndexes());
print('B3 collection validation'); printjson(db.getCollectionInfos({name:'products'})[0]?.options?.validator);
print('A1 revenue for completed orders by day (UTC)');
printjson(db.orders.aggregate([
  {$match:{status:'Completed', order_date:{$type:'date'}}},
  {$group:{_id:{$dateToString:{format:'%Y-%m-%d',date:'$order_date',timezone:'UTC'}},orders:{$sum:1},revenue:{$sum:{$ifNull:['$total_amount','$total']}}}},
  {$sort:{_id:1}}
]).toArray());
print('A2 product unit sales and gross sales');
printjson(db.orders.aggregate([
  {$match:{status:'Completed'}}, {$unwind:'$items'},
  {$group:{_id:'$items.product_code',units:{$sum:'$items.quantity'},gross:{$sum:'$items.subtotal'}}},
  {$sort:{units:-1,_id:1}}, {$limit:10}
]).toArray());
print('A3 order status and retry summaries');
printjson(db.orders.aggregate([{$group:{_id:'$status',orders:{$sum:1}}},{$sort:{orders:-1,_id:1}}]).toArray());
printjson(db.nosql_outbox.aggregate([{$match:{pending:true}},{$group:{_id:'$kind',events:{$sum:1}}}]).toArray());
print('A4 winning plan and examined documents');
const plan = db.products.find({code}).explain('executionStats');
printjson({winningPlan:plan.queryPlanner.winningPlan, keys:plan.executionStats.totalKeysExamined, documents:plan.executionStats.totalDocsExamined});
