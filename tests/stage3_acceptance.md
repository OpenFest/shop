# Stage 3 acceptance tests

Run these against a staging copy after applying Stage 3 migration. Use test products/variants and never use a real card with the MOCK gateway.

## A. Migration and legacy history

1. Apply `003_stage3_payments.sql` once after Stage 2.
2. Confirm that all previously `paid`/`fulfilled` orders have one `legacy` payment row with status `approved`.
3. Confirm pending Pre-orders did not receive a fake payment row.
4. Run `verify_stage3.sql`; the duplicate-approved, duplicate-active, paid-with-backorder and invalid-inventory result sets should be empty.
5. Confirm `payments.idempotency_key` is NULL only for imported legacy rows.

## B. Cash Pre-order checkout

1. Create an available Pre-order with multiple variants.
2. Confirm it is pending, its items are reserved and it has no payment attempt yet.
3. Log in as cashier and choose Cash.
4. Confirm one payment row appears with `provider=cash`, `status=approved`, `payment_method=cash`.
5. Confirm the order becomes `paid`, `orders.payment_method=cash`, and on-hand and reserved quantities are both reduced by the collected quantities.
6. Confirm the related stock movement has negative physical and reservation deltas.

## C. MOCK POS Pre-order checkout

1. Explicitly set `POS_MOCK_ENABLED=1` in staging. If the variable is unset, POS mock must remain disabled (fail-closed).
2. Create a fully reserved Pre-order and choose POS at the desk.
3. Confirm the payment history shows `provider=mockpos`, status `approved`, and a `MOCK-POS-...` reference.
4. Confirm the order becomes paid and stock is consumed once.
5. Retry the same payment request with the same idempotency key (simulate a lost response). Confirm no second payment row or second stock deduction is created.
6. Confirm the UI explicitly says MOCK and the reference is not represented as a real transaction.
7. Unset `POS_MOCK_ENABLED` and confirm a POS attempt is safely marked `failed`, with no simulated approval.

## D. Desk sale and known decline/failure

1. Create a desk sale with enough free physical stock.
2. Confirm stock is temporarily reserved before payment finalization.
3. Approve via Cash or MOCK POS and confirm the order becomes paid and physical stock decreases exactly once.
4. In a test gateway build, force an explicit POS decline. Confirm payment is `declined`, order stays pending, desk checkout reservations are released, physical stock is unchanged, and FIFO is rerun for pending Pre-orders.
5. Retry with a new idempotency key. Confirm a new payment row is created and the old declined attempt remains visible.
6. Set `POS_MOCK_ENABLED=0`. Confirm a POS attempt is `failed`, is not recorded as declined/approved, and temporary desk reservations are released.

## E. Unknown POS outcome and reconciliation

1. In a test gateway build, throw a transport exception after the attempt is committed.
2. Confirm the payment becomes `unknown`, the order remains pending and desk/preorder quantities remain reserved.
3. Confirm a second payment attempt and cancellation are rejected while the payment is unknown.
4. As a cashier, confirm there are no reconciliation controls.
5. As admin, confirm **Confirm successful** requires a real terminal/provider reference for POS. Use a test reference only in staging.
6. Confirm successful reconciliation marks the payment approved, order paid and consumes reserved stock exactly once.
7. Repeat with **Confirm declined**. Confirm the payment becomes declined. For a desk order, reservation is released and FIFO is rerun. For a Pre-order, its customer reservation remains until the order is paid or cancelled.
8. Confirm `processing` cannot be reconciled until it is at least two minutes old.

## F. Cash unknown reconciliation

1. In a test build, simulate failure during final database finalization after the cashier confirmed cash.
2. Confirm the payment is unknown and stock remains held.
3. As admin, manually confirm that cash was physically received; no POS reference is required.
4. Confirm order and stock are finalized once.

## G. Idempotency and concurrency

1. Submit the same create-order request twice with the same `request_key`; confirm only one order exists.
2. Submit the same payment request twice with the same `idempotency_key`; confirm only one attempt exists and the gateway is not called twice.
3. Reuse one idempotency key for a different order or payment method; confirm HTTP 409.
4. Start two different payment attempts concurrently for the same order; only one should become active.
5. Confirm an approved payment cannot be duplicated by another key (database unique index plus order status validation).

## H. History and totals

1. Confirm the payment history table shows recent attempts and staff attribution.
2. Confirm pending/declined/unknown attempts do not increase paid turnover.
3. Confirm retries do not double-count turnover; only the order's approved completion contributes.
4. Confirm a legacy paid order appears as a single `legacy` approved payment row.
