-- Run after database/003_stage3_payments.sql.
-- These queries are read-only verification aids; review any unexpected rows.

-- 1) Payments table and indexes.
SELECT to_regclass('public.payments') AS payments_table;
SELECT indexname, indexdef
FROM pg_indexes
WHERE schemaname = 'public'
  AND tablename IN ('payments', 'orders')
  AND (indexname LIKE '%payment%' OR indexname = 'uq_orders_request_key')
ORDER BY tablename, indexname;

-- 2) Existing paid/fulfilled orders should have an approved payment history row.
SELECT o.id, o.order_number, o.status, o.payment_method
FROM orders o
WHERE o.status IN ('paid', 'fulfilled')
  AND NOT EXISTS (
      SELECT 1 FROM payments p
      WHERE p.order_id = o.id AND p.status = 'approved'
  )
ORDER BY o.id;

-- 3) There must be no order with multiple approved payment records.
SELECT order_id, COUNT(*) AS approved_count
FROM payments
WHERE status = 'approved'
GROUP BY order_id
HAVING COUNT(*) > 1;

-- 4) There must be no order with multiple active attempts.
SELECT order_id, COUNT(*) AS active_attempt_count
FROM payments
WHERE status IN ('initiated', 'processing', 'unknown')
GROUP BY order_id
HAVING COUNT(*) > 1;

-- 5) Review outstanding/uncertain payment attempts.
SELECT p.id, o.order_number, p.payment_method, p.provider, p.status,
       p.amount_eur, p.transaction_ref, p.error_code, p.error_message,
       p.created_at, p.updated_at
FROM payments p
JOIN orders o ON o.id = p.order_id
WHERE p.status IN ('initiated', 'processing', 'unknown')
ORDER BY p.id;

-- 6) Orders should never be paid while still carrying unpaid backorder quantities.
SELECT o.id, o.order_number, o.status,
       SUM(oi.quantity - oi.reserved_quantity) AS not_reserved_quantity
FROM orders o
JOIN order_items oi ON oi.order_id = o.id
WHERE o.status IN ('paid', 'fulfilled')
GROUP BY o.id, o.order_number, o.status
HAVING SUM(oi.quantity - oi.reserved_quantity) > 0;

-- 7) Physical inventory constraints should remain valid.
SELECT id, sku, on_hand_qty, reserved_qty, available_qty
FROM product_variants
WHERE on_hand_qty < 0 OR reserved_qty < 0 OR reserved_qty > on_hand_qty;


-- 8) Non-legacy provider transaction references must be unique.
SELECT provider, transaction_ref, COUNT(*) AS duplicate_count
FROM payments
WHERE transaction_ref IS NOT NULL AND provider <> 'legacy'
GROUP BY provider, transaction_ref
HAVING COUNT(*) > 1;

-- 9) Every non-legacy attempt must have an idempotency key.
SELECT id, order_id, provider, status
FROM payments
WHERE provider <> 'legacy' AND idempotency_key IS NULL;

-- 10) Review failed/declined attempts separately from uncertain attempts.
SELECT p.id, o.order_number, p.provider, p.payment_method, p.status,
       p.error_code, p.error_message, p.created_at, p.completed_at
FROM payments p
JOIN orders o ON o.id = p.order_id
WHERE p.status IN ('declined', 'failed')
ORDER BY p.id DESC;
