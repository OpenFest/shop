-- Verification for migration 011 (main mailbox for new pre-orders).

-- 1) Setting column exists: expect 1 row.
SELECT column_name FROM information_schema.columns
WHERE table_name = 'store_settings' AND column_name = 'order_notification_email';

-- 2) Outbox accepts the 'new_order' kind: expect 1 row containing 'new_order'.
SELECT pg_get_constraintdef(oid) FROM pg_constraint
WHERE conname = 'order_notifications_kind_check' AND pg_get_constraintdef(oid) LIKE '%new_order%';

-- 3) Configured mailbox (NULL or empty means disabled): expect 1 row.
SELECT order_notification_email FROM store_settings WHERE id = 1;
