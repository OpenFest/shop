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
4. **Preserve your deployed Vue 3.5.46 bundle** at `frontend/vendor/vue/3.5.46/` and keep `index.html` referencing `./vendor/vue/3.5.46/vue.global.prod.js`. The source archive includes Vue 3.5.46 because the 3.5.46 binary is deployment-specific and was not present in the source package used to build this release.
5. No SQL migration is required. Do not re-run migrations 001–008.
6. Run `php tests/storefront_home_alignment_test.php` and the existing regression suite.

## Fresh deployment checklist

1. Create the PostgreSQL database and user, then apply `database/001_stage1.sql` … `database/010_stage10_email_notifications.sql` in order. Check each stage with the matching `database/verify_stage*.sql`.
2. Copy `config/.env.example` to `/etc/preorder-shop/.env` (outside the web root) and fill it in.
3. `php tools/check_config.php` and `php tools/health_check.php` — both must pass.
4. Create the first admin: `STAFF_USERNAME=admin STAFF_ROLE=admin STAFF_PASSWORD='long-password' php tools/create_staff.php`.
5. Schedule the jobs below.

## Command-line tools and scheduled jobs

All tools are CLI-only (they refuse web requests) and read the same `.env`. Run them as the web-server user, e.g. `sudo -u www-data php tools/<tool>.php`.

| Tool | Schedule | Purpose |
|---|---|---|
| `tools/backup_database.php` | **cron, daily** | `pg_dump` into `BACKUP_DIR`; removes dumps older than `BACKUP_RETENTION_DAYS`. |
| `tools/send_order_notifications.php` | **cron, every 5 min** | Retries customer e-mails that were not delivered immediately. Only needed when `MAIL_ENABLED=1`. |
| `tools/purge_audit_log.php --apply` | **cron, weekly or monthly** | Deletes non-essential audit rows (logins, POS chatter, image and FIFO-rebalance events) older than `AUDIT_RETENTION_DAYS`. Financial and catalogue events are kept forever. Run without `--apply` first for a dry run. |
| `tools/health_check.php` | after deploy / monitoring | Verifies PHP extensions, DB, `pg_dump` and configuration. |
| `tools/check_config.php` | after editing `.env` | Validates the configuration. |
| `tools/create_staff.php` | once, then as needed | Creates a staff account (see usage in the file header). |
| `tools/restore_database.php <dump> [--apply]` | manual | Restores a backup; dry run unless `--apply`. |

Example crontab for the web-server user:

```cron
15 2 * * *  php /var/www/html/tools/backup_database.php
*/5 * * * * php /var/www/html/tools/send_order_notifications.php
30 3 * * 0  php /var/www/html/tools/purge_audit_log.php --apply
```

Without the backup cron there are no backups; without the notification cron failed e-mails are never retried (the first attempt still happens right after the order change).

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

The source archive contains Vue 3.5.46. Existing deployments that have already upgraded to Vue 3.5.46 should preserve that directory and the corresponding script reference when deploying this package.

## Private and generated data

The real `/etc/preorder-shop/.env`, database contents/backups and uploaded product photographs are intentionally excluded. Preserve these from the existing installation.
