# Pre-order & Desk Platform — v1.7.10 (Stage 8.10)

Complete project package upgraded from v1.7.9.

## What's new in v1.7.10

- Removed the informational FIFO/backorder notice (`shop-fifo-note`) from the public storefront. Per-variant FIFO and backorder behaviour remains enforced by the backend and is unchanged.
- Removed the separate visible-product-count/filter-status row (`shop-result-line`) above the catalogue.
- The catalogue now starts immediately inside the shop layout, aligned with the top of the sticky cart.
- Search, category filtering, product cards, product details, cart behaviour and empty-catalog messages are unchanged.

## Existing functionality retained

- Public storefront and private `/backbone` staff entry.
- Staff login, admin/cashier permissions and audit log.
- Product catalogue with image galleries, variant selection and product administration.
- Desk sales, F2 search focus and keyboard-wedge barcode scanning.
- Locally hosted Code 128 barcode renderer with admin-controlled visibility.
- Independent per-SKU FIFO allocation and backorder handling.
- myPOS JSON-RPC and cash payment processing with payment history.
- Order details, confirmation preview, reporting, backups and health checks.
- Standalone PHP `.env` loader.

## Upgrade from v1.7.9

1. Back up the database and application files.
2. Deploy the complete v1.7.10 project package.
3. Preserve `/etc/preorder-shop/.env` and `uploads/products/`.
4. **Preserve your deployed Vue 3.5.46 bundle** at `frontend/vendor/vue/3.5.46/` and keep `index.html` referencing `./vendor/vue/3.5.46/vue.global.prod.js`. The source archive includes Vue 3.5.13 because the 3.5.46 binary is deployment-specific and was not present in the source package used to build this release.
5. No SQL migration is required. Do not re-run migrations 001–008.
6. Run `php tests/storefront_home_alignment_test.php` and the existing regression suite.

## Tests

```bash
php tests/storefront_home_alignment_test.php
php tests/barcode_visibility_setting_static_test.php
php tests/stage8_ui_layout_test.php
php tests/role_access_regression_test.php
php tests/stage7_catalog_static_test.php
php tests/stage8_order_confirmation_static_test.php
php tests/ui_visual_regression_test.php
php tests/desk_cart_sticky_test.php
node tests/f2_global_focus_test.js
node tests/code128_barcode_test.js
php tests/barcode_screen_geometry_test.php
node tests/desk_barcode_scanner_test.js
node tests/keyboard_wedge_test.js
node tests/vue_local_bundle_test.js
php tests/barcode_scanner_static_test.php
php tests/desk_scanner_scroll_static_test.php
php tests/private-adapter-tests.php
php tests/stage6_static_security_test.php
php tests/reservation_release_static_test.php
php tests/stage2_per_variant_fifo_unit_test.php
```

Automated static/unit checks do not replace browser, PostgreSQL, Apache, myPOS or physical scanner acceptance tests.

## Database

No database migration is required for v1.7.10. This release only changes the public storefront layout. It does not modify orders, payments, stock, reservations, FIFO allocation, staff permissions or application settings.

## Vue version note

The source archive contains Vue 3.5.13. Existing deployments that have already upgraded to Vue 3.5.46 should preserve that directory and the corresponding script reference when deploying this package.

## Private and generated data

The real `/etc/preorder-shop/.env`, database contents/backups and uploaded product photographs are intentionally excluded. Preserve these from the existing installation.
