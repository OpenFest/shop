-- Main mailbox that receives information about new pre-orders
-- Prerequisite: migrations 001-010 are already applied. Take a database backup first.
-- NULL or empty means that no staff notification is sent.

BEGIN;

ALTER TABLE store_settings
    ADD COLUMN IF NOT EXISTS order_notification_email VARCHAR(254);

COMMENT ON COLUMN store_settings.order_notification_email IS
    'Main mailbox that receives an e-mail for every new pre-order. NULL disables it. Requires MAIL_ENABLED=1.';

ALTER TABLE order_notifications
    DROP CONSTRAINT IF EXISTS order_notifications_kind_check;

ALTER TABLE order_notifications
    ADD CONSTRAINT order_notifications_kind_check
    CHECK (kind IN ('created', 'ready', 'paid', 'cancelled', 'new_order'));

COMMIT;
