-- Pre-order & Desk Platform - fresh installation schema (final state of migrations 001-011)
-- Use ONLY on an empty database. Existing installations upgrade with the numbered
-- migrations in database/ instead. Verify the result with database/verify_install.sql.
--
-- The core tables (products, product_variants, orders, order_items, stock_movements,
-- store_settings) were created by the original proof of concept and are not part of
-- the numbered migrations; they are defined here in their final form.
-- No staff user is created: use tools/create_staff.php.

BEGIN;

-- Core catalogue ----------------------------------------------------------------

CREATE TABLE products (
    id SERIAL PRIMARY KEY,
    name VARCHAR(160) NOT NULL,
    category VARCHAR(80),
    short_description VARCHAR(300),
    description TEXT,
    image_url TEXT,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    is_featured BOOLEAN NOT NULL DEFAULT FALSE,
    display_order INTEGER NOT NULL DEFAULT 0,
    preorder_stock_policy VARCHAR(20) NOT NULL DEFAULT 'stock_only',
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    CONSTRAINT chk_products_preorder_stock_policy
        CHECK (preorder_stock_policy IN ('stock_only', 'backorder'))
);

CREATE INDEX idx_products_storefront_order
    ON products (is_active, is_featured DESC, display_order, id DESC);

CREATE TABLE product_images (
    id BIGSERIAL PRIMARY KEY,
    product_id INT NOT NULL REFERENCES products(id) ON DELETE CASCADE,
    image_url TEXT NOT NULL,
    alt_text VARCHAR(200),
    sort_order INTEGER NOT NULL DEFAULT 0,
    is_primary BOOLEAN NOT NULL DEFAULT FALSE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    CONSTRAINT chk_product_images_sort_order CHECK (sort_order >= 0)
);

-- At most one primary image per product. A product may temporarily have none.
CREATE UNIQUE INDEX uq_product_images_one_primary
    ON product_images (product_id)
    WHERE is_primary = TRUE;

CREATE INDEX idx_product_images_gallery
    ON product_images (product_id, sort_order, id);

CREATE TABLE product_variants (
    id SERIAL PRIMARY KEY,
    product_id INT NOT NULL REFERENCES products(id) ON DELETE RESTRICT,
    sku VARCHAR(64) NOT NULL,
    label VARCHAR(120) NOT NULL,
    price_eur NUMERIC(10, 2) NOT NULL CHECK (price_eur >= 0),
    -- Legacy compatibility mirror of available_qty, maintained by a trigger.
    stock_qty INT NOT NULL DEFAULT 0,
    on_hand_qty INT NOT NULL DEFAULT 0,
    reserved_qty INT NOT NULL DEFAULT 0,
    available_qty INT GENERATED ALWAYS AS (on_hand_qty - reserved_qty) STORED,
    allow_preorder BOOLEAN NOT NULL DEFAULT TRUE,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    display_order INTEGER NOT NULL DEFAULT 0,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    CONSTRAINT chk_product_variants_on_hand_nonnegative CHECK (on_hand_qty >= 0),
    CONSTRAINT chk_product_variants_reserved_valid CHECK (reserved_qty >= 0 AND reserved_qty <= on_hand_qty)
);

-- Case-insensitive SKU uniqueness.
CREATE UNIQUE INDEX uq_product_variants_sku_normalized
    ON product_variants (UPPER(BTRIM(sku)));

CREATE INDEX idx_variants_product_active_order
    ON product_variants (product_id, is_active, display_order, id);

CREATE FUNCTION sync_legacy_stock_qty_from_inventory()
RETURNS TRIGGER AS $$
BEGIN
    NEW.stock_qty := NEW.on_hand_qty - NEW.reserved_qty;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER trg_sync_legacy_stock_qty
BEFORE INSERT OR UPDATE ON product_variants
FOR EACH ROW
EXECUTE FUNCTION sync_legacy_stock_qty_from_inventory();

COMMENT ON COLUMN product_variants.stock_qty IS
    'Legacy compatibility mirror of available_qty. Application logic must use on_hand_qty, reserved_qty and available_qty.';
COMMENT ON COLUMN product_variants.on_hand_qty IS
    'Physical quantity currently in the store/warehouse, including reserved units.';
COMMENT ON COLUMN product_variants.reserved_qty IS
    'Physical units allocated to pending Pre-order lines.';
COMMENT ON COLUMN product_variants.available_qty IS
    'Generated value: on_hand_qty - reserved_qty.';

-- Staff accounts and security -----------------------------------------------------

CREATE TABLE staff_users (
    id BIGSERIAL PRIMARY KEY,
    username VARCHAR(80) NOT NULL,
    password_hash TEXT NOT NULL,
    role VARCHAR(16) NOT NULL CHECK (role IN ('admin', 'cashier')),
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    session_version INTEGER NOT NULL DEFAULT 1,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    last_login_at TIMESTAMPTZ
);

CREATE UNIQUE INDEX uq_staff_users_username_ci
    ON staff_users (LOWER(BTRIM(username)));

CREATE INDEX idx_staff_users_active
    ON staff_users (is_active)
    WHERE is_active = TRUE;

CREATE TABLE audit_log (
    id BIGSERIAL PRIMARY KEY,
    actor_staff_id BIGINT REFERENCES staff_users(id) ON DELETE SET NULL,
    actor_username VARCHAR(80),
    actor_role VARCHAR(16),
    actor_type VARCHAR(16) NOT NULL DEFAULT 'staff'
        CHECK (actor_type IN ('staff', 'public', 'anonymous', 'system')),
    event_key VARCHAR(80) NOT NULL,
    entity_type VARCHAR(40),
    entity_id VARCHAR(80),
    summary VARCHAR(240) NOT NULL,
    details JSONB NOT NULL DEFAULT '{}'::jsonb
        CHECK (jsonb_typeof(details) = 'object'),
    request_id VARCHAR(32),
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE INDEX idx_audit_log_created
    ON audit_log (created_at DESC, id DESC);
CREATE INDEX idx_audit_log_event_created
    ON audit_log (event_key, created_at DESC, id DESC);
CREATE INDEX idx_audit_log_actor_created
    ON audit_log (actor_staff_id, created_at DESC, id DESC);
CREATE INDEX idx_audit_log_entity
    ON audit_log (entity_type, entity_id, created_at DESC);

-- Login rate limiting stores only a keyed digest of username + REMOTE_ADDR.
-- Raw IP addresses and passwords are never stored in this table.
CREATE TABLE staff_login_throttles (
    key_hash CHAR(64) PRIMARY KEY,
    failure_count INTEGER NOT NULL DEFAULT 0 CHECK (failure_count >= 0),
    window_started_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    blocked_until TIMESTAMPTZ,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE INDEX idx_staff_login_throttles_updated
    ON staff_login_throttles (updated_at);

-- Orders ----------------------------------------------------------------------------

-- Customer-facing order numbers. Gaps are acceptable and expected.
CREATE SEQUENCE order_number_seq AS BIGINT START WITH 1 INCREMENT BY 1;

CREATE TABLE orders (
    id SERIAL PRIMARY KEY,
    order_number VARCHAR(40) NOT NULL UNIQUE,
    request_key UUID,
    channel VARCHAR(16) NOT NULL CHECK (channel IN ('preorder', 'desk')),
    status VARCHAR(16) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'paid', 'cancelled')),
    customer_name VARCHAR(160),
    customer_contact VARCHAR(160),
    customer_email VARCHAR(254),
    payment_method VARCHAR(32) CHECK (payment_method IN ('pay_later', 'cash', 'pos_terminal')),
    total_eur NUMERIC(10, 2) NOT NULL DEFAULT 0 CHECK (total_eur >= 0),
    pos_tx_ref VARCHAR(120),
    pickup_code VARCHAR(8),
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

-- Idempotent order creation: a repeated HTTP request cannot create a second order.
CREATE UNIQUE INDEX uq_orders_request_key
    ON orders (request_key)
    WHERE request_key IS NOT NULL;

CREATE UNIQUE INDEX uq_orders_pickup_code
    ON orders (UPPER(pickup_code))
    WHERE pickup_code IS NOT NULL;

CREATE INDEX idx_orders_created_at_desc
    ON orders (created_at DESC);

CREATE INDEX idx_orders_status_created_at_desc
    ON orders (status, created_at DESC);

-- FIFO allocation of pending Pre-orders.
CREATE INDEX idx_orders_pending_preorder_fifo
    ON orders (id ASC)
    WHERE channel = 'preorder' AND status = 'pending';

COMMENT ON COLUMN orders.request_key IS
    'Client-supplied UUID preventing duplicate order creation after a retry or lost HTTP response.';
COMMENT ON COLUMN orders.pickup_code IS
    'Random 6-digit verification code for Pre-orders, generated server-side. NULL for desk orders.';

CREATE TABLE order_items (
    id SERIAL PRIMARY KEY,
    order_id INT NOT NULL REFERENCES orders(id) ON DELETE CASCADE,
    variant_id INT NOT NULL REFERENCES product_variants(id) ON DELETE RESTRICT,
    quantity INT NOT NULL CHECK (quantity > 0),
    reserved_quantity INT NOT NULL DEFAULT 0,
    unit_price_eur NUMERIC(10, 2) NOT NULL CHECK (unit_price_eur >= 0),
    -- Historical product identity of the line, unaffected by later catalogue edits.
    product_name_snapshot VARCHAR(160) NOT NULL,
    variant_label_snapshot VARCHAR(120) NOT NULL,
    sku_snapshot VARCHAR(64) NOT NULL,
    CONSTRAINT chk_order_items_reserved_quantity
        CHECK (reserved_quantity >= 0 AND reserved_quantity <= quantity)
);

CREATE INDEX idx_order_items_variant_order
    ON order_items (variant_id, order_id);

CREATE INDEX idx_order_items_pending_reservation
    ON order_items (order_id, variant_id)
    WHERE reserved_quantity < quantity;

COMMENT ON COLUMN order_items.reserved_quantity IS
    'Physical quantity reserved for this order line. Backordered quantity is quantity - reserved_quantity.';

CREATE TABLE stock_movements (
    id BIGSERIAL PRIMARY KEY,
    variant_id INT NOT NULL REFERENCES product_variants(id) ON DELETE RESTRICT,
    delta_qty INT NOT NULL,
    reserved_delta_qty INT NOT NULL DEFAULT 0,
    stock_model_version SMALLINT NOT NULL DEFAULT 1,
    reason VARCHAR(64) NOT NULL,
    reference_id VARCHAR(64),
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE INDEX idx_stock_movements_created_at_desc
    ON stock_movements (created_at DESC);

CREATE INDEX idx_stock_movements_model_created
    ON stock_movements (stock_model_version, created_at DESC);

COMMENT ON COLUMN stock_movements.delta_qty IS
    'Physical on-hand delta (stock_model_version = 1).';
COMMENT ON COLUMN stock_movements.reserved_delta_qty IS
    'Reservation delta (stock_model_version = 1).';

-- Payments --------------------------------------------------------------------------

CREATE TABLE payments (
    id BIGSERIAL PRIMARY KEY,
    order_id INT NOT NULL REFERENCES orders(id) ON DELETE RESTRICT,
    payment_method VARCHAR(32) NOT NULL
        CHECK (payment_method IN ('cash', 'pos_terminal')),
    provider VARCHAR(32) NOT NULL
        CHECK (provider IN ('cash', 'mockpos', 'POS', 'legacy')),
    status VARCHAR(20) NOT NULL
        CHECK (status IN ('initiated', 'processing', 'approved', 'declined', 'unknown', 'failed')),
    amount_eur NUMERIC(10, 2) NOT NULL CHECK (amount_eur >= 0),
    currency CHAR(3) NOT NULL DEFAULT 'EUR' CHECK (currency = 'EUR'),
    idempotency_key UUID,
    transaction_ref VARCHAR(120),
    provider_payment_id VARCHAR(120),
    error_code VARCHAR(64),
    error_message VARCHAR(500),
    response_payload JSONB,
    fiscal_print_result VARCHAR(32),
    receipt_number BIGINT,
    invoice_number BIGINT,
    z_number BIGINT,
    receipt_date VARCHAR(40),
    fiscal_warning VARCHAR(500),
    created_by BIGINT REFERENCES staff_users(id) ON DELETE SET NULL,
    resolved_by BIGINT REFERENCES staff_users(id) ON DELETE SET NULL,
    resolution_note VARCHAR(500),
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    completed_at TIMESTAMPTZ,
    CHECK (provider = 'legacy' OR idempotency_key IS NOT NULL)
);

CREATE UNIQUE INDEX uq_payments_idempotency_key
    ON payments (idempotency_key)
    WHERE idempotency_key IS NOT NULL;

-- An order can have only one successful payment.
CREATE UNIQUE INDEX uq_payments_one_approved_per_order
    ON payments (order_id)
    WHERE status = 'approved';

-- Unknown/processing attempts must be resolved before another attempt is allowed.
CREATE UNIQUE INDEX uq_payments_one_active_attempt_per_order
    ON payments (order_id)
    WHERE status IN ('initiated', 'processing', 'unknown');

CREATE INDEX idx_payments_order_created
    ON payments (order_id, created_at DESC, id DESC);

CREATE INDEX idx_payments_status_created
    ON payments (status, created_at DESC);

CREATE INDEX idx_payments_method_created
    ON payments (payment_method, created_at DESC);

-- A provider transaction reference must not be attached to two payments.
CREATE UNIQUE INDEX uq_payments_provider_transaction_ref
    ON payments (provider, transaction_ref)
    WHERE transaction_ref IS NOT NULL AND provider <> 'legacy';

CREATE UNIQUE INDEX uq_payments_provider_payment_id
    ON payments (provider, provider_payment_id)
    WHERE provider_payment_id IS NOT NULL AND provider <> 'legacy';

CREATE INDEX idx_payments_POS_receipt
    ON payments (z_number, receipt_number)
    WHERE provider = 'POS' AND z_number IS NOT NULL AND receipt_number IS NOT NULL;

CREATE INDEX idx_payments_mypos_receipt
    ON payments (z_number, receipt_number)
    WHERE provider = 'mypos' AND z_number IS NOT NULL AND receipt_number IS NOT NULL;

-- Paid-turnover and daily-revenue reports filter approved payments by completed_at.
CREATE INDEX idx_payments_approved_completed_at
    ON payments (completed_at DESC)
    WHERE status = 'approved' AND completed_at IS NOT NULL;

COMMENT ON TABLE payments IS
    'Durable row-per-attempt payment history. Orders become paid only after an approved payment is finalized with inventory in the same database transaction.';
COMMENT ON COLUMN payments.idempotency_key IS
    'Unique client-supplied UUID for safe retries. NULL is reserved for imported legacy payments.';
COMMENT ON COLUMN payments.response_payload IS
    'Sanitized gateway/conciliation metadata only. Never store PAN, CVV, PIN, track data, or authentication secrets.';
COMMENT ON COLUMN payments.status IS
    'initiated/processing/unknown block new attempts. approved is final success; declined/failed allow a new attempt.';
COMMENT ON COLUMN payments.fiscal_print_result IS
    'Fiscal-printer result returned by PrintReceipt, e.g. SUCCESS or NO_PAPER. Separate from payment status.';
COMMENT ON COLUMN payments.fiscal_warning IS
    'Operator-facing fiscal receipt warning. An approved payment with NO_PAPER must not be retried.';
COMMENT ON COLUMN payments.receipt_number IS
    'Fiscal receipt number returned by the local JSON-RPC cash register.';
COMMENT ON COLUMN payments.z_number IS
    'Fiscal Z report number returned by the local JSON-RPC cash register.';

-- Store settings (singleton row) -----------------------------------------------------

CREATE TABLE store_settings (
    id INT PRIMARY KEY CHECK (id = 1),
    preorder_active BOOLEAN NOT NULL DEFAULT TRUE,
    show_variant_barcodes BOOLEAN NOT NULL DEFAULT TRUE,
    order_notification_email VARCHAR(254),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

INSERT INTO store_settings (id) VALUES (1);

COMMENT ON COLUMN store_settings.show_variant_barcodes IS
    'Controls visual rendering of Code 128 SKU barcodes in the internal Desk module. Scanner input remains enabled when hidden.';
COMMENT ON COLUMN store_settings.order_notification_email IS
    'Main mailbox that receives an e-mail for every new pre-order. NULL disables it. Requires MAIL_ENABLED=1.';

-- E-mail notification outbox ---------------------------------------------------------
-- Queued in the same transaction as the status change and sent after commit (or by
-- tools/send_order_notifications.php), so a mail failure never affects orders.

CREATE TABLE order_notifications (
    id BIGSERIAL PRIMARY KEY,
    order_id BIGINT NOT NULL REFERENCES orders(id) ON DELETE CASCADE,
    kind VARCHAR(20) NOT NULL CHECK (kind IN ('created', 'ready', 'paid', 'cancelled', 'new_order')),
    recipient VARCHAR(254) NOT NULL,
    status VARCHAR(10) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'sent', 'failed', 'skipped')),
    attempts INT NOT NULL DEFAULT 0,
    next_attempt_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    last_error TEXT,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    sent_at TIMESTAMPTZ,
    CONSTRAINT uq_order_notifications_order_kind UNIQUE (order_id, kind)
);

CREATE INDEX idx_order_notifications_pending
    ON order_notifications (next_attempt_at)
    WHERE status = 'pending';

COMMIT;
