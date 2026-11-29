-- Pre-order & Desk PoC — Stage 3 payment attempts migration
-- Version: 1.2.0
-- Prerequisite: Stage 1 and Stage 2 migrations have been applied.
-- IMPORTANT: take a full PostgreSQL backup before running this migration.

BEGIN;

-- Idempotent order creation: a repeated HTTP request cannot create a second order.
ALTER TABLE orders
    ADD COLUMN request_key UUID;

CREATE UNIQUE INDEX uq_orders_request_key
    ON orders (request_key)
    WHERE request_key IS NOT NULL;

CREATE TABLE payments (
    id BIGSERIAL PRIMARY KEY,
    order_id INT NOT NULL REFERENCES orders(id) ON DELETE RESTRICT,
    payment_method VARCHAR(32) NOT NULL
        CHECK (payment_method IN ('cash', 'pos_terminal', 'bank')),
    provider VARCHAR(32) NOT NULL
        CHECK (provider IN ('cash', 'mockpos', 'mypos', 'legacy')),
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
-- Legacy rows are excluded because historical identifiers may have come from
-- older systems with different provider namespaces.
CREATE UNIQUE INDEX uq_payments_provider_transaction_ref
    ON payments (provider, transaction_ref)
    WHERE transaction_ref IS NOT NULL AND provider <> 'legacy';

CREATE UNIQUE INDEX uq_payments_provider_payment_id
    ON payments (provider, provider_payment_id)
    WHERE provider_payment_id IS NOT NULL AND provider <> 'legacy';

-- Preserve historical payment information for orders paid before Stage 3.
-- These entries are marked as legacy because the original payment payloads
-- and full attempt lifecycle were not stored in v1.0/v1.1.
INSERT INTO payments (
    order_id,
    payment_method,
    provider,
    status,
    amount_eur,
    currency,
    transaction_ref,
    response_payload,
    created_at,
    updated_at,
    completed_at
)
SELECT
    o.id,
    CASE
        WHEN o.payment_method IN ('cash', 'pos_terminal', 'bank') THEN o.payment_method
        ELSE 'cash'
    END,
    'legacy',
    'approved',
    o.total_eur,
    'EUR',
    o.pos_tx_ref,
    jsonb_build_object(
        'legacy_import', TRUE,
        'original_order_status', o.status,
        'original_payment_method', o.payment_method
    ),
    o.created_at,
    o.created_at,
    o.created_at
FROM orders o
WHERE o.status IN ('paid', 'fulfilled')
  AND NOT EXISTS (
      SELECT 1 FROM payments p WHERE p.order_id = o.id AND p.status = 'approved'
  );

COMMENT ON TABLE payments IS
    'Durable row-per-attempt payment history. Orders become paid only after an approved payment is finalized with inventory in the same database transaction.';
COMMENT ON COLUMN payments.idempotency_key IS
    'Unique client-supplied UUID for safe retries. NULL is reserved for imported legacy payments.';
COMMENT ON COLUMN payments.response_payload IS
    'Sanitized gateway/conciliation metadata only. Never store PAN, CVV, PIN, track data, or authentication secrets.';
COMMENT ON COLUMN payments.status IS
    'initiated/processing/unknown block new attempts. approved is final success; declined/failed allow a new attempt.';
COMMENT ON COLUMN orders.request_key IS
    'Client-supplied UUID preventing duplicate order creation after a retry or lost HTTP response.';

COMMIT;
