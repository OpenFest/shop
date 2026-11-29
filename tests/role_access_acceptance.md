# Role access acceptance — v1.6.2

Run these checks on staging with one active `admin` profile and one active `cashier` profile.

## Cashier

- [ ] After login, the internal navigation shows exactly **Гише** and **Поръчки**.
- [ ] The Desk view allows product/SKU search, adding sellable variants to the desk cart, quantity changes and completing a sale by cash or myPOS.
- [ ] The Desk view shows only the free-to-sell quantity. It does not show physical, reserved or backordered quantities.
- [ ] The Desk view does not show the stock `−1` / `+1` adjustment controls.
- [ ] The Orders view supports order search, filtering, order details, payment of eligible pending orders and cancellation of pending orders.
- [ ] A cashier cannot open other internal modules through the UI or by manipulating Vue state.
- [ ] Direct GET requests for `staff_bootstrap`, `catalog_products`, `staff_payments`, `staff_movements`, `staff_users`, `audit_log` and `report_summary` return HTTP 403.
- [ ] Direct POST requests for `toggle_preorder`, `create_product`, `update_product`, `update_variant`, `add_product_image`, `upload_product_image`, `set_product_primary_image`, `delete_product_image`, `add_variant`, `set_product_stock_policy`, `adjust_stock`, `create_staff_user`, `update_staff_user`, `mypos_health` and `resolve_payment` return HTTP 403.
- [ ] `staff_context` for a cashier contains the product data needed for Desk, but omits `summary`, `on_hand_qty`, `reserved_qty` and `backordered_qty`.
- [ ] `staff_orders` and `order_detail` continue to work for cashiers.
- [ ] `create_order` with channel `desk`, `pay_order` and `cancel_order` continue to work for cashiers under the existing validation and business rules.

## Admin

- [ ] Admin sees all internal modules: Гише, Поръчки, Каталог, Склад, Плащания, Менажиране, Екип, Одит and Статистики.
- [ ] Admin retains stock adjustment/restock, payment ledger, manual payment reconciliation, reports, catalogue editing, team management and audit access.
- [ ] Admin `staff_context` includes the financial summary and detailed stock information.

## Public storefront

- [ ] Public catalogue and customer Pre-order submission remain unchanged.
- [ ] Cashier role restrictions do not prevent public customers from creating Pre-order reservations.

No database migration is required for v1.6.2.
