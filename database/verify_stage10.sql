-- Verification for migration 010 (e-mail notifications).

-- 1) Column exists: expect 1 row.
SELECT column_name FROM information_schema.columns
WHERE table_name = 'orders' AND column_name = 'customer_email';

-- 2) Outbox table and pending index exist: expect 1 row each.
SELECT table_name FROM information_schema.tables WHERE table_name = 'order_notifications';
SELECT indexname FROM pg_indexes WHERE indexname = 'idx_order_notifications_pending';

-- 3) At most one notification per order and kind: expect 0 rows.
SELECT order_id, kind, COUNT(*) FROM order_notifications GROUP BY 1, 2 HAVING COUNT(*) > 1;
