-- Pre-order pickup code
-- Prerequisite: migrations 001-008 are already applied. Take a database backup first.
-- Pre-orders get a short random pickup code, shown to the customer at creation and
-- used together with the order number to verify the customer at the desk.
-- Existing orders keep a NULL code.

BEGIN;

ALTER TABLE orders
    ADD COLUMN IF NOT EXISTS pickup_code VARCHAR(8);

CREATE UNIQUE INDEX IF NOT EXISTS uq_orders_pickup_code
    ON orders (UPPER(pickup_code))
    WHERE pickup_code IS NOT NULL;

COMMENT ON COLUMN orders.pickup_code IS
    'Random 6-character verification code for Pre-orders, generated server-side. NULL for desk orders and orders created before migration 009.';

COMMIT;
