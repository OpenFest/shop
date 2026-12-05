-- Verification for a fresh installation (database/install.sql) or a fully migrated database.
-- Read-only. Any row with status FAIL names the problem; all rows must be OK.
-- Run: psql -v ON_ERROR_STOP=1 -f database/verify_install.sql <database>

WITH expected_tables(name) AS (
    VALUES ('products'), ('product_images'), ('product_variants'), ('staff_users'),
           ('audit_log'), ('staff_login_throttles'), ('orders'), ('order_items'),
           ('stock_movements'), ('payments'), ('store_settings'), ('order_notifications')
),
expected_columns(tbl, col) AS (
    VALUES ('products', 'preorder_stock_policy'), ('products', 'category'), ('products', 'short_description'),
           ('products', 'is_featured'), ('products', 'display_order'), ('products', 'updated_at'),
           ('product_variants', 'on_hand_qty'), ('product_variants', 'reserved_qty'), ('product_variants', 'available_qty'),
           ('product_variants', 'allow_preorder'), ('product_variants', 'is_active'), ('product_variants', 'display_order'),
           ('order_items', 'reserved_quantity'), ('order_items', 'product_name_snapshot'),
           ('order_items', 'variant_label_snapshot'), ('order_items', 'sku_snapshot'),
           ('orders', 'request_key'), ('orders', 'pickup_code'), ('orders', 'customer_email'),
           ('stock_movements', 'reserved_delta_qty'), ('stock_movements', 'stock_model_version'),
           ('payments', 'idempotency_key'), ('payments', 'fiscal_print_result'), ('payments', 'receipt_number'),
           ('payments', 'invoice_number'), ('payments', 'z_number'), ('payments', 'receipt_date'), ('payments', 'fiscal_warning'),
           ('staff_users', 'session_version'),
           ('store_settings', 'storefront_enabled'), ('store_settings', 'show_variant_barcodes'), ('store_settings', 'order_notification_email')
),
expected_indexes(name) AS (
    VALUES ('uq_product_variants_sku_normalized'), ('uq_staff_users_username_ci'), ('uq_orders_request_key'),
           ('uq_orders_pickup_code'), ('idx_orders_pending_preorder_fifo'), ('idx_order_items_pending_reservation'),
           ('uq_payments_idempotency_key'), ('uq_payments_one_approved_per_order'),
           ('uq_payments_one_active_attempt_per_order'), ('uq_payments_provider_transaction_ref'),
           ('uq_payments_provider_payment_id'), ('idx_payments_approved_completed_at'),
           ('idx_payments_pos_receipt'), ('uq_product_images_one_primary'),
           ('idx_order_notifications_pending'), ('idx_audit_log_created'), ('idx_staff_login_throttles_updated'),
           ('idx_stock_movements_created_at_desc')
),
checks(check_name, ok) AS (
    SELECT 'table ' || t.name, to_regclass('public.' || t.name) IS NOT NULL FROM expected_tables t
    UNION ALL
    SELECT 'column ' || c.tbl || '.' || c.col,
           EXISTS (SELECT 1 FROM information_schema.columns i
                   WHERE i.table_schema = 'public' AND i.table_name = c.tbl AND i.column_name = c.col)
    FROM expected_columns c
    UNION ALL
    SELECT 'index ' || x.name,
           EXISTS (SELECT 1 FROM pg_indexes WHERE schemaname = 'public' AND indexname = x.name)
    FROM expected_indexes x
    UNION ALL
    SELECT 'sequence order_number_seq', to_regclass('public.order_number_seq') IS NOT NULL
    UNION ALL
    SELECT 'trigger trg_sync_legacy_stock_qty',
           EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'trg_sync_legacy_stock_qty' AND NOT tgisinternal)
    UNION ALL
    SELECT 'available_qty is a generated column',
           EXISTS (SELECT 1 FROM information_schema.columns
                   WHERE table_schema = 'public' AND table_name = 'product_variants'
                     AND column_name = 'available_qty' AND is_generated = 'ALWAYS')
    UNION ALL
    SELECT 'payment methods are cash and pos_terminal only',
           EXISTS (SELECT 1 FROM pg_constraint
                   WHERE conrelid = 'public.payments'::regclass AND contype = 'c'
                     AND pg_get_constraintdef(oid) LIKE '%payment_method%'
                     AND pg_get_constraintdef(oid) LIKE '%pos_terminal%')
           AND NOT EXISTS (SELECT 1 FROM pg_constraint
                           WHERE conrelid = 'public.payments'::regclass AND contype = 'c'
                             AND pg_get_constraintdef(oid) LIKE '%bank%')
    UNION ALL
    SELECT 'notification kinds include new_order',
           EXISTS (SELECT 1 FROM pg_constraint
                   WHERE conrelid = 'public.order_notifications'::regclass AND contype = 'c'
                     AND pg_get_constraintdef(oid) LIKE '%new_order%')
    UNION ALL
    SELECT 'store_settings singleton row id=1 exists', (SELECT COUNT(*) FROM store_settings WHERE id = 1) = 1
    UNION ALL
    SELECT 'store_settings has no other rows', NOT EXISTS (SELECT 1 FROM store_settings WHERE id <> 1)
    UNION ALL
    SELECT 'show_variant_barcodes is BOOLEAN NOT NULL default TRUE',
           EXISTS (SELECT 1 FROM information_schema.columns
                   WHERE table_schema = 'public' AND table_name = 'store_settings'
                     AND column_name = 'show_variant_barcodes' AND data_type = 'boolean'
                     AND is_nullable = 'NO' AND column_default = 'true')
    UNION ALL
    SELECT 'storefront_enabled is BOOLEAN NOT NULL default TRUE',
           EXISTS (SELECT 1 FROM information_schema.columns
                   WHERE table_schema = 'public' AND table_name = 'store_settings'
                     AND column_name = 'storefront_enabled' AND data_type = 'boolean'
                     AND is_nullable = 'NO' AND column_default = 'true')
    UNION ALL
    SELECT 'no order has several approved payments',
           NOT EXISTS (SELECT 1 FROM payments WHERE status = 'approved' GROUP BY order_id HAVING COUNT(*) > 1)
    UNION ALL
    SELECT 'no order has several active payment attempts',
           NOT EXISTS (SELECT 1 FROM payments WHERE status IN ('initiated', 'processing', 'unknown')
                       GROUP BY order_id HAVING COUNT(*) > 1)
    UNION ALL
    SELECT 'no non-legacy provider reference is duplicated',
           NOT EXISTS (SELECT 1 FROM payments WHERE transaction_ref IS NOT NULL AND provider <> 'legacy'
                       GROUP BY provider, transaction_ref HAVING COUNT(*) > 1)
    UNION ALL
    SELECT 'no non-legacy payment lacks an idempotency key',
           NOT EXISTS (SELECT 1 FROM payments WHERE provider <> 'legacy' AND idempotency_key IS NULL)
    UNION ALL
    SELECT 'every paid order has an approved payment',
           NOT EXISTS (SELECT 1 FROM orders o WHERE o.status = 'paid'
                       AND NOT EXISTS (SELECT 1 FROM payments p WHERE p.order_id = o.id AND p.status = 'approved'))
    UNION ALL
    SELECT 'no paid order carries unreserved quantity',
           NOT EXISTS (SELECT 1 FROM orders o JOIN order_items oi ON oi.order_id = o.id
                       WHERE o.status = 'paid' GROUP BY o.id HAVING SUM(oi.quantity - oi.reserved_quantity) > 0)
    UNION ALL
    SELECT 'inventory quantities are valid',
           NOT EXISTS (SELECT 1 FROM product_variants
                       WHERE on_hand_qty < 0 OR reserved_qty < 0 OR reserved_qty > on_hand_qty)
    UNION ALL
    SELECT 'at most one primary image per product',
           NOT EXISTS (SELECT 1 FROM product_images WHERE is_primary GROUP BY product_id HAVING COUNT(*) > 1)
    UNION ALL
    SELECT 'a non-empty gallery has exactly one primary image',
           NOT EXISTS (SELECT 1 FROM product_images GROUP BY product_id
                       HAVING COUNT(*) FILTER (WHERE is_primary) <> 1)
    UNION ALL
    SELECT 'no duplicate pickup codes',
           NOT EXISTS (SELECT 1 FROM orders WHERE pickup_code IS NOT NULL
                       GROUP BY UPPER(pickup_code) HAVING COUNT(*) > 1)
    UNION ALL
    SELECT 'at most one notification per order and kind',
           NOT EXISTS (SELECT 1 FROM order_notifications GROUP BY order_id, kind HAVING COUNT(*) > 1)
)
SELECT check_name, CASE WHEN ok THEN 'OK' ELSE 'FAIL' END AS status
FROM checks
ORDER BY ok, check_name;

-- Informational: uncertain payment attempts need a manual review.
SELECT p.id, o.order_number, p.provider, p.status, p.error_code, p.created_at
FROM payments p
JOIN orders o ON o.id = p.order_id
WHERE p.status IN ('initiated', 'processing', 'unknown')
ORDER BY p.id;
