-- Pre-order & Desk PoC - Stage 1 migration
-- Version: 1.0.0
-- Run after taking a full database backup.
-- This migration is intentionally additive. It does not change stock semantics
-- or introduce the payments/reservation tables planned for later stages.

BEGIN;

-- Case-insensitive SKU uniqueness. The preflight check gives a clear error
-- instead of silently changing or merging existing SKU values.
DO $$
BEGIN
    IF EXISTS (
        SELECT 1
        FROM product_variants
        GROUP BY UPPER(BTRIM(sku))
        HAVING COUNT(*) > 1
    ) THEN
        RAISE EXCEPTION 'Cannot create case-insensitive SKU index: duplicate SKUs differ only by case or whitespace. Resolve duplicates first.';
    END IF;
END
$$;

CREATE UNIQUE INDEX IF NOT EXISTS uq_product_variants_sku_normalized
    ON product_variants (UPPER(BTRIM(sku)));

CREATE INDEX IF NOT EXISTS idx_orders_created_at_desc
    ON orders (created_at DESC);

CREATE INDEX IF NOT EXISTS idx_orders_status_created_at_desc
    ON orders (status, created_at DESC);

CREATE INDEX IF NOT EXISTS idx_stock_movements_created_at_desc
    ON stock_movements (created_at DESC);

-- A monotonic sequence avoids relying on a small random suffix when generating
-- customer-facing order numbers. Gaps are acceptable and expected.
CREATE SEQUENCE IF NOT EXISTS order_number_seq AS BIGINT START WITH 1 INCREMENT BY 1;

-- Internal staff accounts. No default user/password is created by this migration.
CREATE TABLE IF NOT EXISTS staff_users (
    id BIGSERIAL PRIMARY KEY,
    username VARCHAR(80) NOT NULL,
    password_hash TEXT NOT NULL,
    role VARCHAR(16) NOT NULL CHECK (role IN ('admin', 'cashier')),
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    last_login_at TIMESTAMPTZ
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_staff_users_username_ci
    ON staff_users (LOWER(BTRIM(username)));

CREATE INDEX IF NOT EXISTS idx_staff_users_active
    ON staff_users (is_active)
    WHERE is_active = TRUE;

COMMIT;
