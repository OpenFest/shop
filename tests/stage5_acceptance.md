# Stage 5 acceptance tests — v1.4.0

Run in staging with the Stage 4.2 (`v1.3.2`) database and application backup available. Stage 5 changes the staff operational UI and read/report APIs; it must not change Pre-order, FIFO allocation, payment, myPOS or stock mutation rules.

## 1. Upgrade and compatibility

- Back up the database and current `v1.3.2` files.
- Apply `database/005_stage5_reporting_indexes.sql` exactly once.
- Run `database/verify_stage5.sql`; confirm the report index exists and the approved-attempt check returns no rows.
- Deploy `frontend/index.html` and `backend/api.php` together.
- Confirm `GET ?action=version` returns `1.4.0`.
- Confirm public storefront, staff login, cashier/admin roles and logout still work.
- Confirm `MYPOS_JSONRPC_URL`, `MYPOS_TIMEOUT_SECONDS=180`, operator, cash desk, department and VAT configuration remain unchanged.

## 2. Desk quick workflow

- Log in as a cashier and open the desk tab.
- Press F2; focus should move to the SKU search field.
- Enter an exact SKU and press Enter; one unit should be added to the desk cart.
- Add another SKU and adjust quantity with `+`, `−`, and remove controls.
- Confirm the cart total and item count update correctly.
- Attempt to exceed free stock; the UI should block the addition and the server must still reject any tampered request.
- Use “Изчисти сметката”; confirm only after the confirmation prompt.
- Complete one cash and one myPOS staging sale; confirm the existing Stage 3/4 payment and stock behaviour is unchanged.

## 3. Server-side order filters and pagination

- Confirm only one page of order rows is returned per request (default 20; API accepts 10–100).
- Search by order number, customer name, contact, POS reference, item name, variant label, SKU and payment reference.
- Filter by channel (`preorder`/`desk`), order status, payment method and readiness (`ready`/`waiting`).
- Filter by start/end date, including a single-sided date range.
- Confirm date interpretation uses `APP_TIMEZONE` (default `Europe/Sofia`) regardless of PostgreSQL server timezone.
- Change filters while on a later page; the UI should reset to page 1.
- Request a page beyond the result set; the API should clamp to the last available page rather than return a misleading empty page.
- Confirm CSV export clearly exports only the currently displayed page and reflects active filters.

## 4. Order detail view

- Open order details from the order list and from a payment row.
- Confirm customer, contact, order channel/status, total, creation time, line items, SKU, quantity, unit price, reserved quantity and backordered quantity.
- Confirm the full payment attempt history is shown newest first, including method, provider, amount, status, fiscal receipt metadata, errors and manual reconciliation note.
- Open a missing/non-existent order ID through an authenticated API request; expect HTTP 404 with a safe message.
- Close the dialog with the close button, backdrop and Escape key.

## 5. Payment history filters and pagination

- Confirm payment list is paginated server-side.
- Search by order number, transaction reference, provider, error code and error text.
- Filter by payment status and method.
- Filter by date range, including start-only/end-only.
- Confirm unknown/processing attempts remain visually prominent and admin reconciliation actions remain admin-only.
- Confirm cash/card/maybe legacy payment records still show correct labels and fiscal metadata.
- Use the CSV button and confirm the export includes only the current page, with the current filters applied.

## 6. Stock movement filters and pagination

- Confirm stock movements are paginated server-side.
- Search by product, variant, SKU, reason and reference.
- Filter by date range.
- Confirm physical delta and reserved delta are shown separately.
- Confirm historical `stock_model_version=0` movements are identified as historical and remain unchanged.
- Use the CSV button and confirm the export includes only the current page, with the current filters applied.

## 7. Period reports

- Run report for today, last 7 days, last 30 days and current month.
- Select a custom period and confirm the report refreshes.
- Try reversed dates; the frontend should reject them before request.
- Try a range longer than 366 calendar days through the API; expect HTTP 422.
- Confirm paid turnover is derived from approved payment `completed_at`, not order creation time.
- Confirm cash/POS and desk/Pre-order subtotals reconcile to paid turnover for the period.
- Confirm daily revenue uses the `Europe/Sofia` local calendar date by default, including payments near local midnight and daylight-saving transitions.
- Confirm pending and order-count metrics are based on order creation date and current status; the UI's report-basis note explains this.
- Confirm top products use item quantities/revenue from orders with an approved payment in the selected period.
- Confirm historical `legacy` payments are approximate: their imported `completed_at` was seeded from the original order creation timestamp.

## 8. Security and regression

- Call `staff_orders`, `order_detail`, `staff_payments`, `staff_movements` and `report_summary` without an authenticated staff session; expect HTTP 401.
- Call these endpoints with an expired/missing CSRF session token; expect HTTP 419 as implemented by the existing staff API contract.
- Confirm public storefront bootstrap does not expose orders, customer contacts, payments or staff movement data.
- Confirm `mypos_health`, payment attempts, unknown-result reconciliation, FIFO reservation allocation, cancellation release, backorder and stock restock flows behave as in v1.3.2.
- Confirm no endpoint in Stage 5 starts or repeats a payment.

## 9. Environment and verification limits

- Set `APP_TIMEZONE=Europe/Sofia` (or another valid IANA timezone supported by PHP and PostgreSQL).
- The report SQL explicitly converts local date boundaries with `AT TIME ZONE`, so its answer is not dependent on PostgreSQL's session timezone.
- Run `php -l backend/api.php`, `node --check` against the extracted frontend script, and `php tests/private-adapter-tests.php`.
- A full SQL integration run is still required on your PostgreSQL staging database; package preparation environment does not provide `pdo_pgsql` or a PostgreSQL server.
