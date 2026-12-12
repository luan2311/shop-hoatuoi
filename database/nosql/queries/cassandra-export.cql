COPY flower_analytics.views_by_user_month TO '/tmp/flower-views-by-user-month.csv' WITH HEADER = TRUE;
COPY flower_analytics.views_by_product_day TO '/tmp/flower-views-by-product-day.csv' WITH HEADER = TRUE;
COPY flower_analytics.order_events_by_order TO '/tmp/flower-order-events.csv' WITH HEADER = TRUE;
COPY flower_analytics.activity_by_user_month TO '/tmp/flower-activity-by-user-month.csv' WITH HEADER = TRUE;
