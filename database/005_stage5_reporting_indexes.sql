-- Pre-order & Desk PoC - Stage 5 reporting index migration
-- Version: 1.4.0
-- Prerequisite: migrations 001-004 are already applied.
-- This migration is additive and does not alter business data or stock semantics.
-- Take a database backup before applying migrations in production.

BEGIN;

-- The reporting screens filter approved payments by completed_at. Existing
-- payment indexes cover attempts by created_at, but not this report dimension.
CREATE INDEX IF NOT EXISTS idx_payments_approved_completed_at
    ON payments (completed_at DESC)
    WHERE status = 'approved' AND completed_at IS NOT NULL;

COMMENT ON INDEX idx_payments_approved_completed_at IS
    'Supports Stage 5 paid-turnover and daily-revenue reports by local payment completion date.';

COMMIT;
