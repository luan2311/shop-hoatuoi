-- Run after creating the schema in an empty restore environment.
-- TTL-bearing history requires the SSTable or outbox replay procedure.
COPY flower_analytics.order_events_by_order FROM '/tmp/flower-order-events.csv' WITH HEADER = TRUE;
