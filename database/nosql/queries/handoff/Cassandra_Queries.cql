-- Dán từng bài. Các bài ghi chỉ dành cho môi trường QA cô lập.

-- C01 PASS
-- CONSISTENCY LOCAL_ONE;
-- INSERT INTO views_by_user_month (user_id,bucket,at,event_id,product_code) VALUES ('PRACTICE_RUN','2026-12','2026-12-12T00:00:00.000Z','PRACTICE_RUN','AC-PVN297') USING TTL 300;
-- SELECT product_code FROM views_by_user_month WHERE user_id='PRACTICE_RUN' AND bucket='2026-12' AND at='2026-12-12T00:00:00.000Z' AND event_id='PRACTICE_RUN';

-- C02 PASS
CONSISTENCY LOCAL_ONE;
SELECT status,at FROM order_events_by_order WHERE order_code='AC-HD-0001';

-- C03 PASS
-- CONSISTENCY LOCAL_ONE;
-- UPDATE views_by_user_month USING TTL 300 SET product_code='FIXTURE' WHERE user_id='PRACTICE_RUN' AND bucket='2026-12' AND at='2026-12-12T00:00:00.000Z' AND event_id='PRACTICE_RUN';
-- SELECT product_code FROM views_by_user_month WHERE user_id='PRACTICE_RUN' AND bucket='2026-12' AND at='2026-12-12T00:00:00.000Z' AND event_id='PRACTICE_RUN';

-- C04 PASS
-- CONSISTENCY LOCAL_ONE;
-- DELETE FROM views_by_user_month WHERE user_id='PRACTICE_RUN' AND bucket='2026-12' AND at='2026-12-12T00:00:00.000Z' AND event_id='PRACTICE_RUN';
-- SELECT product_code FROM views_by_user_month WHERE user_id='PRACTICE_RUN' AND bucket='2026-12' AND at='2026-12-12T00:00:00.000Z' AND event_id='PRACTICE_RUN';

-- C05 PASS
CONSISTENCY LOCAL_ONE;
SELECT at,event_id FROM views_by_product_day WHERE product_code='AC-PVN297' AND bucket='2026-12-12' LIMIT 5;

-- C06 PASS
CONSISTENCY LOCAL_ONE;
SELECT at FROM views_by_product_day WHERE product_code='AC-PVN297' AND bucket='2026-12-12' AND at >= '2026-12-12T00:00:00Z' AND at < '2026-12-13T00:00:00Z' LIMIT 10;

-- C07 PASS
CONSISTENCY LOCAL_ONE;
SELECT TTL(user_id) AS remaining FROM views_by_product_day WHERE product_code='AC-PVN297' AND bucket='2026-12-12' LIMIT 5;

-- C08 PASS
CONSISTENCY LOCAL_ONE;
SELECT kind,subject FROM activity_by_user_month WHERE user_id='4804f9b02ab4a6e87c5e5558' AND bucket='2026-12' LIMIT 8;

-- C09 PASS
-- CONSISTENCY LOCAL_ONE;
-- SERIAL CONSISTENCY LOCAL_SERIAL;
-- INSERT INTO views_by_user_month (user_id,bucket,at,event_id,product_code) VALUES ('PRACTICE_RUN','2026-12','2026-12-12T00:00:00.000Z','PRACTICE_RUN','AC-PVN297') IF NOT EXISTS USING TTL 300;
-- INSERT INTO views_by_user_month (user_id,bucket,at,event_id,product_code) VALUES ('PRACTICE_RUN','2026-12','2026-12-12T00:00:00.000Z','PRACTICE_RUN','AC-PVN297') IF NOT EXISTS USING TTL 300;

-- C10 PASS
-- CONSISTENCY LOCAL_ONE;
-- BEGIN UNLOGGED BATCH
-- INSERT INTO views_by_user_month (user_id,bucket,at,event_id,product_code) VALUES ('PRACTICE_RUN','2026-12','2026-12-12T00:00:00.000Z','PRACTICE_RUN','AC-PVN297') USING TTL 300;
-- INSERT INTO views_by_user_month (user_id,bucket,at,event_id,product_code) VALUES ('PRACTICE_RUN','2026-12','2026-12-12T00:00:00.000Z','PRACTICE_RUN','AC-PVN297') USING TTL 300;
-- APPLY BATCH;
-- SELECT event_id FROM views_by_user_month WHERE user_id='PRACTICE_RUN' AND bucket='2026-12';
