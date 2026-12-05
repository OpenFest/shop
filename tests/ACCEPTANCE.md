# Acceptance checklist

Manual checks for a staging environment (real PostgreSQL, Apache, myPOS endpoint, scanner). The automated PHP tests in this folder do not replace them. Set up the database with `database/install.sql` and confirm `database/verify_install.sql` returns only `OK` rows. Use test products and low-value items.

## 1. Access and sessions

- [ ] `/frontend/` (incognito) shows only the storefront, with no link or tab to the staff area, even when a staff session cookie exists.
- [ ] `/backbone` and `/backbone/` load the staff entry; without a session the staff login appears. Refreshing while logged in restores the session.
- [ ] After logout the browser stays on `/backbone` and shows the login. Logging in again immediately works (no "session expired" error).
- [ ] Vue and API requests resolve from `/frontend/` and `/backend/api.php`; Vue loads from the local `vendor/vue/<pinned-version>/vue.global.prod.js` with no CDN request, also with external network disabled.
- [ ] Knowing `/backbone` grants nothing: admin-only actions called unauthenticated return 401, as cashier 403.
- [ ] Production: `APP_ENV=production`, `APP_SECRET` of at least 32 bytes, login over HTTPS works and plain HTTP is rejected. Session cookie has `Secure`, `HttpOnly`, `SameSite=Lax`.
- [ ] Sessions expire after the idle timeout and absolute lifetime. Changing a user's role, deactivating the account or resetting its password invalidates its session on the next request.
- [ ] A mismatched Origin is rejected. A missing or invalid CSRF token returns HTTP 419.
- [ ] The 8th failed login for one username/source blocks further attempts for 15 minutes; a successful login clears the throttle.
- [ ] Responses carry `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, `Permissions-Policy`, `Cache-Control: no-store` and HSTS over HTTPS. `/database`, `/tools`, `/tests`, `/docs`, `/config` and `/backend/config` are not downloadable.
- [ ] `POS_MOCK_ENABLED=0` in production.

## 2. Roles

### Cashier

- [ ] Navigation shows exactly **Гише** and **Поръчки**; no other module is reachable through the UI or Vue state.
- [ ] Desk shows only the free-to-sell quantity (no physical, reserved or backordered quantities) and no stock `−1`/`+1` controls.
- [ ] Orders: search, filters, details, payment of eligible pending orders and cancellation of pending orders work.
- [ ] Direct GET `staff_bootstrap`, `catalog_products`, `staff_payments`, `staff_movements`, `staff_users`, `audit_log`, `report_summary` return 403.
- [ ] Direct POST of admin actions (`toggle_preorder`, `create_product`, `update_product`, `update_variant`, image actions, `add_variant`, `set_product_stock_policy`, `adjust_stock`, staff user actions, `update_variant_barcode_visibility`, `update_order_notification_email`, `cancel_all_pending_orders`) return 403.
- [ ] `staff_context` omits `summary`, `on_hand_qty`, `reserved_qty`, `backordered_qty`. `staff_orders`, `order_detail`, `create_order` (desk), `pay_order` and `cancel_order` still work.

### Admin

- [ ] All modules are visible: Гише, Поръчки, Каталог, Склад, Плащания, Менажиране, Екип, Одит, Статистики.
- [ ] Admin keeps stock adjustment/restock, payment ledger and reconciliation, reports, catalogue editing, team management and audit access; `staff_context` includes the financial summary and stock detail.

### Public

- [ ] The public catalogue and customer Pre-order submission work without login; cashier restrictions do not affect them.

## 3. Storefront and catalogue

- [ ] Image-card grid; search matches name, category, description, SKU and variant label; category filter can be reset.
- [ ] Product details show full description and gallery; thumbnails switch the main image. Photos are shown uncropped (tall and wide), without hover zoom, also in the cart.
- [ ] Variants show correct SKU, price and availability/backorder message. Inactive products and variants are hidden.
- [ ] A stock-only variant cannot exceed its free quantity; backorder variants stay orderable at zero stock.
- [ ] Cart quantities can be changed and items removed; the remove action is visually distinct from `+`/`−`.
- [ ] Submitting uses server-side prices and inventory (tampered browser values change nothing). Customer name/contact are optional.
- [ ] Pre-order orders receive a 6-digit pickup code, shown to the customer; desk orders have none.

### Product management (admin)

- [ ] Admin can search active and inactive products and edit name, category, descriptions, stock policy, active/featured state and display order; description textareas are full width.
- [ ] Images: add by HTTP/HTTPS URL; upload JPEG/PNG/WebP up to 5 MB; non-image content, misleading extensions and SVG are rejected; at most 12 per product.
- [ ] Primary image selection works. Deleting a non-primary image keeps the primary; deleting the primary selects the next; deleting the last clears the cover.
- [ ] Variant SKU, label, price, Pre-order permission, activation and order can be edited. Price changes affect new orders only.
- [ ] Deactivating a product or variant hides it from new orders without breaking pending ones; rows referenced by orders or stock movements are never hard-deleted.
- [ ] Editing products never changes physical or reserved stock and never creates or changes payments.
- [ ] Cashier has no access to catalogue editing or its endpoints.

### Historical integrity

- [ ] Order lines store product name, variant label, SKU and unit price at creation. After renaming or repricing, older orders and their fiscal receipts still show the original values.

## 4. Inventory and FIFO

FIFO queues are independent per variant (`product_variants.id`), served by ascending `orders.id`, then `order_items.id`. An order is ready for payment only when all its lines are fully reserved. An incomplete line never blocks other variants.

- [ ] **Unrelated backorder:** Socks (stock 0, backorder) has an older order for 12. T-shirt (5 free) and Hoodie (6 free) orders for 5 and 6 are accepted and fully reserved. The Socks order stays unready.
- [ ] **FIFO within a variant:** older Socks order for 12, newer for 3, stock 0. Restock 10 → older gets 10, newer 0. Restock 5 more → older gets its last 2 first, then newer gets 3.
- [ ] **Mixed order:** 2 Socks (backorder) + 1 T-shirt (stock-only). T-shirt is reserved immediately, Socks stay backordered, the order is not ready until Socks are fully reserved.
- [ ] **Stock-only limit:** ordering more T-shirts than its free stock is rejected for T-shirt only.
- [ ] **Cancellation:** cancelling a partially reserved order releases only its reservations, and they go to the next pending order of the same variant. An order cannot be paid before all lines are reserved.
- [ ] **Rebalance:** admin **Преразпредели чакащи Pre-order** allocates previously unallocated quantities; a second run allocates nothing new. Not available to cashiers (403).
- [ ] Restock invokes the per-variant allocator.

## 5. Desk (Гише)

- [ ] Each variant row shows a Code 128 barcode of its exact SKU in a fixed-height area.
- [ ] Add by **Добави** and by scanning a SKU (keyboard wedge, suffix `Enter`, no prefix). Repeat scans increment by one; the stock check rejects extras; an unknown SKU shows the not-found message and leaves the cart unchanged. Short, hyphenated and lowercase SKUs scan correctly.
- [ ] Scanning works with the search field focused (focus stays) and with focus elsewhere in Desk, without moving focus or scrolling. Five consecutive scans near the bottom of a long list keep the scroll position and all are added.
- [ ] Scanning does nothing while a dialog is open or on another module.
- [ ] **F2** switches to Гише and focuses the search field from every module and role (also while typing in another input). It does not repeat on key hold, does nothing while a dialog is open or after logout, and reveals nothing on `/frontend/`.
- [ ] The cart panel is sticky on viewports wider than 880px, stops at its container's bottom, and becomes static at 880px and below.
- [ ] Product and cart rows show uncropped thumbnails with a placeholder for missing images.
- [ ] Cart controls (`+`, `−`, remove, **Изчисти сметката** with confirmation) work and totals update.
- [ ] Barcode visibility (admin, Менажиране): enabled by default; disabling hides barcodes and frees the column, scanning printed labels still works, and the setting persists after reload. Audit shows `settings.variant_barcodes_visibility_changed`.

## 6. Orders and confirmation

- [ ] Server-side pagination (default 20, API accepts 10–100). Search covers order number, customer, contact, POS reference, item, variant, SKU and payment reference. Filters: channel, status, payment method, readiness, date range (including one-sided), interpreted in `APP_TIMEZONE`. Changing filters resets to page 1; a page beyond the end clamps to the last page. CSV exports only the current page with active filters.
- [ ] Action columns are separate: “Детайли / отказ” and “Плащане”. Cash/POS and cancel appear only for pending orders without an active or unknown payment. A pending Pre-order that is not fully reserved has disabled Cash/POS but can be cancelled. Paid or cancelled orders show only Details. The table scrolls horizontally on narrow screens.
- [ ] Order detail (from Orders and Payments) shows customer, channel, status, total, lines with primary-image thumbnail (or legacy image, or placeholder), SKU, quantity, historical unit price, reserved/backordered quantity, and payment history newest first. A missing order returns 404. It closes with the button, backdrop and Escape.
- [ ] Pre-order confirmation: **Потвърди резервацията** sends no request until the review dialog is confirmed. The dialog lists items, images, variants, SKUs, quantities, prices, customer, counts and total, and warns about backorder. **Назад към редакция** keeps the cart. Final confirmation sends exactly one `create_order`; on error the cart is kept.
- [ ] Desk confirmation: **Приключи продажбата на гише** starts no payment before confirmation. The dialog shows the payment method; for myPOS it warns the terminal starts only after confirmation. Exactly one order/payment attempt starts.
- [ ] The dialogs work at desktop, tablet and 375px width, and with keyboard.

## 7. Payments

Use `POS_MOCK_ENABLED=1` only in staging (unset means mock disabled).

- [ ] **Cash Pre-order:** creating it leaves it pending, reserved, with no payment row. Cashier pays by cash → one `payments` row (`cash`, `approved`), order `paid`, on-hand and reserved reduced by the collected quantities, stock movement with negative deltas.
- [ ] **MOCK POS:** payment `mockpos`, `approved`, reference `MOCK-POS-...`; the UI says MOCK; stock is consumed once. Retrying with the same idempotency key creates no second row or deduction. With the mock disabled the attempt is `failed` and nothing is approved.
- [ ] **Desk sale:** stock is reserved before finalization and consumed exactly once on approval. A decline leaves the order pending, releases desk reservations, keeps stock, reruns FIFO, and a retry with a new key creates a new row while the old one stays visible. A failed (not declined) attempt also releases the reservation.
- [ ] **Unknown outcome:** a transport failure after commit makes the payment `unknown`; the order stays pending and quantities stay reserved. A second attempt and cancellation are blocked. Cashier sees no reconciliation controls. Admin **Confirm successful** needs a real terminal/provider reference for POS; it marks the payment approved, the order paid, and consumes stock once. **Confirm declined** declines it (desk reservation released and FIFO rerun; Pre-order reservation stays). `processing` is reconcilable only after two minutes.
- [ ] **Cash unknown:** a failure during final cash finalization gives `unknown` with stock held; admin confirmation (no reference needed) finalizes once.
- [ ] **Idempotency:** the same `request_key` yields one order; the same `idempotency_key` yields one attempt and one gateway call; reusing a key for another order or method returns 409; two concurrent attempts on one order allow only one active; an approved payment cannot be duplicated.
- [ ] **History and totals:** payment history shows attempts and staff attribution; pending, declined and unknown attempts and retries do not change paid turnover.

### myPOS (JSON-RPC)

Run against the real endpoint (`MYPOS_JSONRPC_URL`, `http://HOST:8090/jsonrpc`, `Content-Type: application/json; charset=utf-8`, 180 s timeout) and check the terminal's fiscal/tender records after each test.

- [ ] **Connection check** (**Провери myPOS**) sends one `ReadItems` request with id `1`; an empty `result` is success. No receipt, payment row or stock change. With the endpoint down it reports a connection error and creates no attempt.
- [ ] **Cash receipt:** `ReadItems` (id 1) precedes `PrintReceipt` (id 2) as separate POSTs. `PrintReceipt` uses `PAYMENT_CASH`, the correct amount, VAT, department, item names, variant labels, quantities, SKU text, order number and thank-you line. On `printResult=SUCCESS` the payment is `approved` (provider `mypos`), the order `paid`, stock consumed once, and receipt/Z numbers stored.
- [ ] **Card receipt:** tender `PAYMENT_CARD`; the response comes from the endpoint, never synthesized. The replay fixture `tests/fixtures/private-adapter-fixture.json` (EUR 55.00, receipt 274, Z 23, `invoiceNumber` 0) yields reference `MYPOS-Z23-R274`; `php tests/private-adapter-tests.php` validates it. The fixture is a replay, not a live terminal test.
- [ ] **Decline:** JSON-RPC error `-37022` → payment `declined`, order pending, desk reservation released, FIFO rerun, new attempt needs a new key.
- [ ] **No paper:** `printResult=NO_PAPER` with matching totals → payment `approved`, order `paid`, stock consumed once, `fiscal_print_result=NO_PAPER` stored, strong UI warning not to retry, no automatic second `PrintReceipt`.
- [ ] **ReadItems failure:** `PrintReceipt` is never sent, the attempt is `failed`, desk reservation released.
- [ ] **Timeout or malformed response after `PrintReceipt`:** payment `unknown`, order pending, reservation held, further attempts blocked; only admin reconciliation resolves it.
- [ ] **Amount/tender mismatch:** `salesTotal` off by 0.01 EUR, wrong tender key, or tender sum short/over each give `unknown`, never paid.
- [ ] **Privacy:** receipt number, invoice number, Z number, date and print result are visible in payment history; `qrCode`, card data, auth headers and credentials are not stored in `payments.response_payload` or logs.

## 8. Management (admin)

- [ ] **Pre-order toggle:** global Pre-order on/off works.
- [ ] **Barcode visibility** and **order notification mailbox** cards use the same button layout. Saving a valid main mailbox address is audited; an invalid address is rejected; clearing it disables staff notifications.
- [ ] **Cancel all pending orders:** shows a confirmation; cancels every pending order, releasing reservations and rerunning FIFO. Orders that cannot be cancelled (e.g. an unknown payment) are skipped without aborting the run. Audit shows `order.bulk_cancelled`.
- [ ] **E-mail** (`MAIL_ENABLED=1`, cron `tools/send_order_notifications.php`): a new Pre-order queues a `new_order` mail to the main mailbox (no pickup code), and customer mails follow created/ready/paid/cancelled with one mail per order and kind. A mail failure never affects the order.

## 9. Reports, payments and stock views

- [ ] **Payments:** server-side pagination and filters (status, method, date, search by order, reference, provider, error). Unknown and processing attempts are prominent; reconciliation is admin-only; the CSV covers the current page.
- [ ] **Stock movements:** paginated and filterable (product, variant, SKU, reason, reference, date). Physical and reserved deltas are shown separately; historical `stock_model_version=0` rows are marked as historical.
- [ ] **Reports:** presets (today, 7 days, 30 days, current month) and custom ranges; reversed dates are rejected in the UI; more than 366 days returns 422. Paid turnover uses approved payment `completed_at`, daily revenue uses the `APP_TIMEZONE` calendar date, and cash/POS and desk/Pre-order subtotals reconcile with turnover. Top products come from orders paid in the period.
- [ ] Switching modules keeps their filters and refreshes the data. Navigation wraps on mobile without horizontal overflow.
- [ ] Public bootstrap exposes no orders, contacts, payments or movements.

## 10. Staff, audit, backup and health

- [ ] Admin can create cashier/admin users (password of 12+ characters), change roles, activate/deactivate and reset passwords. Password hashes are never returned. A user cannot disable or demote themselves, and the last active admin cannot be demoted or deactivated.
- [ ] Audit records logins (success and failure), logout, order creation, payment outcomes, reconciliation, cancellation, stock adjustment, product/variant changes, policy and Pre-order toggles. Admin can filter and paginate; cashier gets no access. Entries contain no passwords, tokens, DB credentials, raw IPs or QR payloads. A simulated audit insert failure does not turn a completed payment into an HTTP error.
- [ ] `php tools/backup_database.php` creates a `0600` custom-format dump outside the document root; retention removes only old `preorder-*.dump` files. `php tools/restore_database.php <dump>` without `--apply` is a dry run; test restores go to a disposable database.
- [ ] `php tools/health_check.php` and `php tools/check_config.php` pass (including `proc_open`, `pg_dump`, `pg_restore`). If separate operational DB accounts are used, the backup account can dump everything and the restore account can restore.
- [ ] Run `php -l backend/api.php`, `node --check` on the extracted frontend script, and every `php tests/*.php`.

## Scanner setup

Keyboard-wedge mode, suffix `Enter`, no prefix or symbology identifier. Physical-key mapping handles typical US-position SKU keys under the Bulgarian layout. Scanners sending `Tab` or another suffix must be reconfigured to send Enter.
