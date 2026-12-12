-- Replace the sample identifiers with those from a real event to inspect results.
-- B1 schema, B2 product partition, B3 order partition
DESCRIBE KEYSPACE flower_analytics;
SELECT at,event_id,user_id FROM flower_analytics.views_by_product_day
  WHERE product_code='TIEN-DEMO-01' AND bucket='2026-12-10' LIMIT 10;
SELECT at,kind,status FROM flower_analytics.order_events_by_order
  WHERE order_code='HD-REPLACE' LIMIT 10;

-- A1 single-partition time slice, A2 expiration, A3 per-user activity read
SELECT at,event_id,product_code FROM flower_analytics.views_by_user_month
  WHERE user_id='REPLACE' AND bucket='2026-12'
    AND at >= '2026-12-10T00:00:00Z' AND at < '2026-12-11T00:00:00Z' LIMIT 25;
SELECT at,subject,TTL(subject) AS remaining_seconds FROM flower_analytics.activity_by_user_month
  WHERE user_id='REPLACE' AND bucket='2026-12' LIMIT 25;
SELECT at,kind,subject FROM flower_analytics.activity_by_user_month
  WHERE user_id='REPLACE' AND bucket='2026-12' ORDER BY at DESC LIMIT 5;
