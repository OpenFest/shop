-- Run after 004_stage4_mypos.sql. Each result set should be reviewed.

-- 1. Required columns exist.
SELECT column_name, data_type
FROM information_schema.columns
WHERE table_schema = current_schema()
  AND table_name = 'payments'
  AND column_name IN (
      'fiscal_print_result', 'receipt_number', 'invoice_number',
      'z_number', 'receipt_date', 'fiscal_warning'
  )
ORDER BY column_name;

-- 2. Existing approved payment history remains intact.
SELECT status, provider, COUNT(*) AS payment_count, SUM(amount_eur) AS amount_eur
FROM payments
GROUP BY status, provider
ORDER BY provider, status;

-- 3. Orders awaiting reconciliation must not be silently paid.
SELECT p.id, o.order_number, p.payment_method, p.provider, p.status,
       p.error_code, p.error_message, p.created_at, p.updated_at
FROM payments p
JOIN orders o ON o.id = p.order_id
WHERE p.status IN ('processing', 'unknown')
ORDER BY p.id DESC;

-- 4. myPOS fiscal receipt records.
SELECT p.id, o.order_number, p.payment_method, p.status,
       p.fiscal_print_result, p.receipt_number, p.z_number,
       p.transaction_ref, p.fiscal_warning
FROM payments p
JOIN orders o ON o.id = p.order_id
WHERE p.provider = 'mypos'
ORDER BY p.id DESC
LIMIT 100;

-- 5. Ensure no duplicate myPOS fiscal references exist.
SELECT z_number, receipt_number, COUNT(*) AS duplicates
FROM payments
WHERE provider = 'mypos' AND z_number IS NOT NULL AND receipt_number IS NOT NULL
GROUP BY z_number, receipt_number
HAVING COUNT(*) > 1;
