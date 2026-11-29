-- Stage 5 verification checks. Run after 005_stage5_reporting_indexes.sql.

SELECT to_regclass('public.idx_payments_approved_completed_at') AS reporting_index;

SELECT
    indexname,
    indexdef
FROM pg_indexes
WHERE schemaname = 'public'
  AND indexname IN (
      'idx_payments_approved_completed_at',
      'idx_orders_created_at_desc',
      'idx_stock_movements_created_at_desc',
      'idx_order_items_pending_reservation'
  )
ORDER BY indexname;

-- Report source sanity: there should never be more than one approved attempt
-- per order because uq_payments_one_approved_per_order enforces that rule.
SELECT order_id, COUNT(*) AS approved_attempts
FROM payments
WHERE status = 'approved'
GROUP BY order_id
HAVING COUNT(*) > 1;

-- This should return no rows if the Stage 3 partial unique index is active.
