-- Pre-order & Desk PoC - Stage 2 inventory/backorder migration
-- Version: 1.1.0
-- Prerequisite: database/001_stage1.sql has been applied.
-- IMPORTANT: take a full PostgreSQL backup before running this migration.
-- This migration is transactional and preserves legacy stock_qty as a
-- compatibility mirror of available_qty. Historical stock movements are
-- labelled stock_model_version = 0 because their old delta_qty semantics
-- combined reservation and physical stock changes.

BEGIN;

-- 1) Product-level policy. Existing products default to stock-only.
ALTER TABLE products
    ADD COLUMN preorder_stock_policy VARCHAR(20) NOT NULL DEFAULT 'stock_only';

ALTER TABLE products
    ADD CONSTRAINT chk_products_preorder_stock_policy
    CHECK (preorder_stock_policy IN ('stock_only', 'backorder'));

-- Products with negative legacy stock_qty are presumed to have been using
-- Stage 1's implicit backorder behaviour. Preserve that behaviour on upgrade.
UPDATE products p
SET preorder_stock_policy = 'backorder'
WHERE EXISTS (
    SELECT 1
    FROM product_variants v
    WHERE v.product_id = p.id
      AND v.stock_qty < 0
);

-- 2) Explicit physical and reserved quantities.
ALTER TABLE product_variants
    ADD COLUMN on_hand_qty INT NOT NULL DEFAULT 0,
    ADD COLUMN reserved_qty INT NOT NULL DEFAULT 0;

-- Legacy stock_qty after this migration mirrors available_qty for backwards
-- visibility only. New application logic must use on_hand_qty/reserved_qty.
UPDATE product_variants v
SET on_hand_qty = GREATEST(
    0,
    v.stock_qty + COALESCE((
        SELECT SUM(oi.quantity)::INT
        FROM order_items oi
        JOIN orders o ON o.id = oi.order_id
        WHERE oi.variant_id = v.id
          AND o.channel = 'preorder'
          AND o.status = 'pending'
    ), 0)
),
reserved_qty = 0;

ALTER TABLE product_variants
    ADD CONSTRAINT chk_product_variants_on_hand_nonnegative CHECK (on_hand_qty >= 0),
    ADD CONSTRAINT chk_product_variants_reserved_valid CHECK (reserved_qty >= 0 AND reserved_qty <= on_hand_qty);

ALTER TABLE product_variants
    ADD COLUMN available_qty INT GENERATED ALWAYS AS (on_hand_qty - reserved_qty) STORED;

-- Each order line records how much of its total quantity has been physically
-- reserved. Backordered quantity is quantity - reserved_quantity.
ALTER TABLE order_items
    ADD COLUMN reserved_quantity INT NOT NULL DEFAULT 0;

ALTER TABLE order_items
    ADD CONSTRAINT chk_order_items_reserved_quantity
    CHECK (reserved_quantity >= 0 AND reserved_quantity <= quantity);

-- Stage 2 movement semantics:
-- delta_qty          = change in physical on-hand stock
-- reserved_delta_qty = change in reserved stock
-- stock_model_version 0 = historic Stage 1 semantics; 1 = Stage 2 semantics
ALTER TABLE stock_movements
    ADD COLUMN reserved_delta_qty INT NOT NULL DEFAULT 0,
    ADD COLUMN stock_model_version SMALLINT NOT NULL DEFAULT 1;

UPDATE stock_movements SET stock_model_version = 0;

-- 3) FIFO indexes.
CREATE INDEX IF NOT EXISTS idx_orders_pending_preorder_fifo
    ON orders (id ASC)
    WHERE channel = 'preorder' AND status = 'pending';

CREATE INDEX IF NOT EXISTS idx_order_items_variant_order
    ON order_items (variant_id, order_id);

CREATE INDEX IF NOT EXISTS idx_order_items_pending_reservation
    ON order_items (order_id, variant_id)
    WHERE reserved_quantity < quantity;

CREATE INDEX IF NOT EXISTS idx_stock_movements_model_created
    ON stock_movements (stock_model_version, created_at DESC);

-- 4) Backfill existing pending Pre-orders in FIFO order.
-- The scheduler reserves available physical units for the oldest order first.
-- If an order remains partially supplied, allocation stops; later orders do
-- not jump ahead, even if they contain different variants. An order is only
-- ready for collection when ALL its lines are fully reserved.
DO $$
DECLARE
    order_row RECORD;
    item_row RECORD;
    available_now INT;
    needed_now INT;
    allocate_now INT;
    complete_order BOOLEAN;
BEGIN
    FOR order_row IN
        SELECT o.id, o.order_number
        FROM orders o
        WHERE o.channel = 'preorder'
          AND o.status = 'pending'
        ORDER BY o.id ASC
        FOR UPDATE
    LOOP
        complete_order := TRUE;

        FOR item_row IN
            SELECT oi.id, oi.variant_id, oi.quantity, oi.reserved_quantity
            FROM order_items oi
            WHERE oi.order_id = order_row.id
            ORDER BY oi.variant_id ASC, oi.id ASC
            FOR UPDATE
        LOOP
            SELECT GREATEST(v.on_hand_qty - v.reserved_qty, 0)
            INTO available_now
            FROM product_variants v
            WHERE v.id = item_row.variant_id
            FOR UPDATE;

            needed_now := item_row.quantity - item_row.reserved_quantity;
            allocate_now := LEAST(needed_now, COALESCE(available_now, 0));

            IF allocate_now > 0 THEN
                UPDATE product_variants
                SET reserved_qty = reserved_qty + allocate_now,
                    updated_at = NOW()
                WHERE id = item_row.variant_id;

                UPDATE order_items
                SET reserved_quantity = reserved_quantity + allocate_now
                WHERE id = item_row.id;
            END IF;

            IF item_row.reserved_quantity + allocate_now < item_row.quantity THEN
                complete_order := FALSE;
            END IF;
        END LOOP;

        IF NOT complete_order THEN
            EXIT;
        END IF;
    END LOOP;
END
$$;

-- Add auditable reservation entries for the migration allocations.
INSERT INTO stock_movements
    (variant_id, delta_qty, reserved_delta_qty, reason, reference_id, stock_model_version)
SELECT
    oi.variant_id,
    0,
    SUM(oi.reserved_quantity)::INT,
    'stage2_migration_reserve',
    o.order_number,
    1
FROM order_items oi
JOIN orders o ON o.id = oi.order_id
WHERE o.channel = 'preorder'
  AND o.status = 'pending'
  AND oi.reserved_quantity > 0
GROUP BY oi.variant_id, o.order_number;

-- 5) Maintain the legacy stock_qty value as available_qty for visibility.
CREATE OR REPLACE FUNCTION sync_legacy_stock_qty_from_inventory()
RETURNS TRIGGER AS $$
BEGIN
    NEW.stock_qty := NEW.on_hand_qty - NEW.reserved_qty;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

DROP TRIGGER IF EXISTS trg_sync_legacy_stock_qty ON product_variants;
CREATE TRIGGER trg_sync_legacy_stock_qty
BEFORE INSERT OR UPDATE ON product_variants
FOR EACH ROW
EXECUTE FUNCTION sync_legacy_stock_qty_from_inventory();

-- Sync existing rows after FIFO allocation (the trigger also applies on UPDATE).
UPDATE product_variants
SET stock_qty = on_hand_qty - reserved_qty;

COMMENT ON COLUMN product_variants.stock_qty IS
    'Legacy compatibility mirror of available_qty. Stage 2 application logic must use on_hand_qty, reserved_qty and available_qty.';
COMMENT ON COLUMN product_variants.on_hand_qty IS
    'Physical quantity currently in the store/warehouse, including reserved units.';
COMMENT ON COLUMN product_variants.reserved_qty IS
    'Physical units allocated to pending Pre-order lines.';
COMMENT ON COLUMN product_variants.available_qty IS
    'Generated value: on_hand_qty - reserved_qty.';
COMMENT ON COLUMN order_items.reserved_quantity IS
    'Physical quantity reserved for this order line. Backordered quantity is quantity - reserved_quantity.';
COMMENT ON COLUMN stock_movements.delta_qty IS
    'For stock_model_version=1, physical on-hand delta. Historic version 0 entries retain Stage 1 semantics.';
COMMENT ON COLUMN stock_movements.reserved_delta_qty IS
    'Reservation delta for stock_model_version=1 movements.';

COMMIT;
