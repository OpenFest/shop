-- Diagnostic only: does not modify data.
-- Replace the example order number with the affected DSK-... order number.

-- 1) Inspect the affected order lines and current aggregate stock reservations.
SELECT
    o.order_number,
    o.channel,
    o.status AS order_status,
    oi.id AS order_item_id,
    oi.variant_id,
    oi.quantity,
    oi.reserved_quantity AS item_reserved_quantity,
    v.sku,
    v.on_hand_qty,
    v.reserved_qty AS variant_reserved_quantity,
    v.available_qty
FROM orders o
JOIN order_items oi ON oi.order_id = o.id
JOIN product_variants v ON v.id = oi.variant_id
WHERE o.order_number = 'REPLACE-WITH-ORDER-NUMBER'
ORDER BY oi.variant_id, oi.id;

-- 2) Compare product_variants.reserved_qty with reservations belonging to
-- currently pending orders. A non-zero difference indicates a stock ledger
-- inconsistency that should be investigated before any manual SQL correction.
WITH pending_reservations AS (
    SELECT
        oi.variant_id,
        SUM(oi.reserved_quantity)::INT AS pending_reserved_quantity
    FROM order_items oi
    JOIN orders o ON o.id = oi.order_id
    WHERE o.status = 'pending'
    GROUP BY oi.variant_id
)
SELECT
    v.id AS variant_id,
    v.sku,
    v.on_hand_qty,
    v.reserved_qty AS variant_reserved_quantity,
    COALESCE(pr.pending_reserved_quantity, 0) AS pending_order_reserved_quantity,
    v.reserved_qty - COALESCE(pr.pending_reserved_quantity, 0) AS difference
FROM product_variants v
LEFT JOIN pending_reservations pr ON pr.variant_id = v.id
WHERE v.reserved_qty <> COALESCE(pr.pending_reserved_quantity, 0)
ORDER BY v.id;

-- Do not manually UPDATE these values based only on this report.
-- Preserve the output and the API request_id for diagnosis.
