CREATE KEYSPACE IF NOT EXISTS flower_analytics
WITH replication = {'class': 'NetworkTopologyStrategy', 'datacenter1': 1};

CREATE TABLE IF NOT EXISTS flower_analytics.views_by_user_month (
  user_id text, bucket text, at timestamp, event_id text, product_code text,
  PRIMARY KEY ((user_id, bucket), at, event_id)
) WITH CLUSTERING ORDER BY (at DESC, event_id ASC);

CREATE TABLE IF NOT EXISTS flower_analytics.views_by_product_day (
  product_code text, bucket text, at timestamp, event_id text, user_id text,
  PRIMARY KEY ((product_code, bucket), at, event_id)
) WITH CLUSTERING ORDER BY (at DESC, event_id ASC);

CREATE TABLE IF NOT EXISTS flower_analytics.order_events_by_order (
  order_code text, at timestamp, event_id text, kind text, status text,
  PRIMARY KEY (order_code, at, event_id)
) WITH CLUSTERING ORDER BY (at DESC, event_id ASC);

CREATE TABLE IF NOT EXISTS flower_analytics.activity_by_user_month (
  user_id text, bucket text, at timestamp, event_id text, kind text, subject text,
  PRIMARY KEY ((user_id, bucket), at, event_id)
) WITH CLUSTERING ORDER BY (at DESC, event_id ASC);

CREATE TABLE IF NOT EXISTS flower_analytics.audit_by_user_month (
  user_id text, bucket text, at timestamp, event_id text, action text, subject text, outcome text,
  PRIMARY KEY ((user_id, bucket), at, event_id)
) WITH CLUSTERING ORDER BY (at DESC, event_id ASC);

CREATE TABLE IF NOT EXISTS flower_analytics.audit_by_day (
  bucket text, at timestamp, event_id text, user_id text, action text, subject text, outcome text,
  PRIMARY KEY ((bucket), at, event_id)
) WITH CLUSTERING ORDER BY (at DESC, event_id ASC);

CREATE TABLE IF NOT EXISTS flower_analytics.audit_action_by_day (
  bucket text, action text, at timestamp, event_id text, user_id text, subject text, outcome text,
  PRIMARY KEY ((bucket, action), at, event_id)
) WITH CLUSTERING ORDER BY (at DESC, event_id ASC);

CREATE TABLE IF NOT EXISTS flower_analytics.audit_action_by_user_month (
  user_id text, bucket text, action text, at timestamp, event_id text, subject text, outcome text,
  PRIMARY KEY ((user_id, bucket, action), at, event_id)
) WITH CLUSTERING ORDER BY (at DESC, event_id ASC);

CREATE TABLE IF NOT EXISTS flower_analytics.search_log_by_day (
  bucket text, at timestamp, event_id text, term text, matches int,
  PRIMARY KEY ((bucket), at, event_id)
) WITH CLUSTERING ORDER BY (at DESC, event_id ASC);

CREATE TABLE IF NOT EXISTS flower_analytics.sales_events_by_day (
  bucket text, order_code text, product_code text, quantity int,
  PRIMARY KEY ((bucket), order_code, product_code)
);
