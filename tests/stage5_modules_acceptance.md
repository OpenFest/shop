# Stage 5.2 module navigation acceptance tests - v1.4.2

## Administrator

- [ ] Login as admin. Navigation shows Гише, Поръчки, Каталог, Склад, Плащания, Менажиране and Статистики.
- [ ] Гише contains product search, SKU Enter workflow, cart editing and checkout; it does not contain the order listing table.
- [ ] Поръчки contains the existing paginated order search, filters, details, payment and cancellation actions.
- [ ] Каталог contains create-product, add-variant and per-product `stock_only`/`backorder` policy controls.
- [ ] Склад contains restock with FIFO allocation and paginated stock movement history.
- [ ] Плащания contains payment history, current filters, CSV export, myPOS connectivity check and admin reconciliation actions.
- [ ] Менажиране contains the global Pre-order on/off control and platform rule summary.
- [ ] Статистики contains period reports, preset date ranges, daily turnover, best sellers and all-time KPI cards.
- [ ] Switching modules retains the current order/payment/movement filters and refreshes the relevant page.
- [ ] Order detail modal opens correctly from Orders and Payments.

## Cashier

- [ ] Login as cashier. Navigation does not show Каталог or Менажиране.
- [ ] Cashier can access Гише, Поръчки, Склад, Плащания and Статистики.
- [ ] Stock history is visible; admin-only catalog creation and product policy endpoints remain inaccessible.
- [ ] Payment history is visible; manual reconciliation controls are not displayed.
- [ ] Attempting to invoke admin-only modules through client-side state does not expose admin operations; server-side role checks remain authoritative.

## Regression

- [ ] F2 focuses SKU search only while in Гише.
- [ ] Existing cash and myPOS sale flows are unchanged.
- [ ] Pre-order readiness, FIFO allocations, cancellation and stock reservations are unchanged.
- [ ] `.env` file is still loaded from `/etc/preorder-shop/.env` and `tools/check_config.php` passes.
- [ ] Mobile-width navigation wraps without horizontal page overflow.
- [ ] No database migration is executed for v1.4.2.
