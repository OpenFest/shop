-- Pre-order & Desk PoC — Stage 4 myPOS JSON-RPC receipt metadata
-- Version: 1.3.0
-- Prerequisite: migrations 001, 002 and 003 are already applied.
-- Take a full PostgreSQL backup before running this migration.

BEGIN;

ALTER TABLE payments
    ADD COLUMN fiscal_print_result VARCHAR(32),
    ADD COLUMN receipt_number BIGINT,
    ADD COLUMN invoice_number BIGINT,
    ADD COLUMN z_number BIGINT,
    ADD COLUMN receipt_date VARCHAR(40),
    ADD COLUMN fiscal_warning VARCHAR(500);

CREATE INDEX idx_payments_mypos_receipt
    ON payments (z_number, receipt_number)
    WHERE provider = 'mypos' AND z_number IS NOT NULL AND receipt_number IS NOT NULL;

COMMENT ON COLUMN payments.fiscal_print_result IS
    'Fiscal-printer result returned by PrintReceipt, e.g. SUCCESS or NO_PAPER. Separate from payment status.';
COMMENT ON COLUMN payments.fiscal_warning IS
    'Operator-facing fiscal receipt warning. An approved payment with NO_PAPER must not be retried.';
COMMENT ON COLUMN payments.receipt_number IS
    'Fiscal receipt number returned by the local JSON-RPC cash register.';
COMMENT ON COLUMN payments.z_number IS
    'Fiscal Z report number returned by the local JSON-RPC cash register.';
COMMENT ON COLUMN payments.response_payload IS
    'Sanitized myPOS JSON-RPC response metadata only. QR payloads and payment card data are deliberately not stored.';

COMMIT;
