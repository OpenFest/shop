-- Verification for migration 009 (pickup code). Expected: every query returns the stated result.

-- 1) Column exists: expect 1 row.
SELECT column_name FROM information_schema.columns
WHERE table_name = 'orders' AND column_name = 'pickup_code';

-- 2) Unique index exists: expect 1 row.
SELECT indexname FROM pg_indexes WHERE indexname = 'uq_orders_pickup_code';

-- 3) No duplicate codes: expect 0 rows.
SELECT UPPER(pickup_code), COUNT(*) FROM orders
WHERE pickup_code IS NOT NULL GROUP BY 1 HAVING COUNT(*) > 1;
