-- Optional customer e-mail and e-mail notification outbox
-- Prerequisite: migrations 001-009 are already applied. Take a database backup first.
-- Notifications are queued in the same transaction as the status change and sent
-- after commit (or by tools/send_order_notifications.php), so a mail failure never
-- affects orders, stock or payments.

BEGIN;

ALTER TABLE orders
    ADD COLUMN IF NOT EXISTS customer_email VARCHAR(254);

CREATE TABLE IF NOT EXISTS order_notifications (
    id BIGSERIAL PRIMARY KEY,
    order_id BIGINT NOT NULL REFERENCES orders(id) ON DELETE CASCADE,
    kind VARCHAR(20) NOT NULL CHECK (kind IN ('created', 'ready', 'paid', 'cancelled')),
    recipient VARCHAR(254) NOT NULL,
    status VARCHAR(10) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'sent', 'failed', 'skipped')),
    attempts INT NOT NULL DEFAULT 0,
    next_attempt_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    last_error TEXT,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    sent_at TIMESTAMPTZ,
    CONSTRAINT uq_order_notifications_order_kind UNIQUE (order_id, kind)
);

CREATE INDEX IF NOT EXISTS idx_order_notifications_pending
    ON order_notifications (next_attempt_at)
    WHERE status = 'pending';

COMMIT;
