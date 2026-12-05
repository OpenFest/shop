# Open Fest Shop - v1.8.12

Version history and per-release notes are in `CHANGELOG.md`; every release is a git tag (`v1.8.12`, …). `VERSION`, `APP_VERSION` in `backend/api.php` and the `app-version` meta tag in `frontend/index.html` must always match (the regression tests check this).

## What's new since v1.7.10

- Main mailbox for new pre-orders (Management); logout followed by login no longer needs a page reload; admin bulk cancel of pending orders; barcode control as a button; removed legacy `fulfilled` status and `bank` payment. See `CHANGELOG.md`.
- Pre-order pickup code (6 digits) and a QR of the order number shown to the customer; F3 global order search; optional customer e-mail with status notifications; "no way to be informed" warnings; audit-log purge tool; POS and cancellation fixes. See `CHANGELOG.md`.

## Existing functionality retained

- Public storefront and private `/backbone` staff entry.
- OpenFest eye logo is served locally from the official OpenFest site.
- Staff login, admin/cashier permissions and audit log.
- Product catalogue with image galleries, variant selection and product administration.
- Desk sales, F2 search focus and keyboard-wedge barcode scanning.
- Locally hosted Code 128 barcode renderer with admin-controlled visibility.
- Independent per-SKU FIFO allocation and backorder handling.
- POS JSON-RPC and cash payment processing with payment history.
- Order details, confirmation preview, reporting, backups and health checks.
- Standalone PHP `.env` loader.

## Upgrade from v1.7.10

1. Back up the database and application files.
2. Before deploying the new application, install a tested revision of the private POS adapter outside the web root and add its absolute path as `POS_ADAPTER_PATH` in the private `.env`. Ensure both the web and CLI users can read it. The existing application continues to use its bundled adapter until the new package is deployed.
3. Deploy the complete v1.8.12 project package.
4. Move `/etc/preorder-shop/.env` to `/etc/open-fest-shop/.env` (and update `PREORDER_ENV_FILE` if set), preserve `uploads/products/`, and add the new `MAIL_*` entries from `config/.env.example`. Keep `DB_NAME` set to the existing database name.
5. Apply the schema changes of migrations 009–011 (pickup code, e-mail notifications, staff order mailbox). Their SQL files were removed from the package; take them from the git history (`git show HEAD~:database/<file>` on the commit before the cleanup), or compare your schema with `database/install.sql`.
6. Apply `database/012_storefront_availability.sql`.
7. Preserve the Vue bundle at `frontend/vendor/vue/3.5.46/` referenced by `index.html`.
8. Add the cron jobs below, then run the regression suite.

## Fresh deployment

Both deployment scenarios use the same PostgreSQL database and PHP application. Choose **one** web server: Apache 2.4 or Nginx. The example configs assume Debian/Ubuntu paths, a project directory of `/var/www/open-fest-shop`, PHP 8.2-FPM and HTTPS certificates from Let's Encrypt; adapt these values to the server.

### Shared PostgreSQL and application setup

1. Install PostgreSQL and the PHP-FPM PostgreSQL extension (`php-pgsql`). Create an application role and an empty database owned by it:

   ```sql
   CREATE ROLE open_fest_app LOGIN PASSWORD 'replace-with-a-long-random-password';
   CREATE DATABASE open_fest_shop OWNER open_fest_app ENCODING 'UTF8';
   ```

2. From the project directory, apply the final schema and verify it:

   ```bash
   psql -h 127.0.0.1 -U open_fest_app -d open_fest_shop -v ON_ERROR_STOP=1 -f database/install.sql
   psql -h 127.0.0.1 -U open_fest_app -d open_fest_shop -v ON_ERROR_STOP=1 -f database/verify_install.sql
   ```

   Every row returned by `verify_install.sql` must be `OK`. The numbered migrations and `verify_stage*.sql` are only for upgrading existing installations.
3. Copy `config/.env.example` to `/etc/open-fest-shop/.env`. Set `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, and `DB_PASS` to the PostgreSQL connection values. Keep the file outside the web root; use mode `0640` and grant read access to the PHP-FPM user through its group.
4. Install the project at `/var/www/open-fest-shop`, including `frontend/vendor/vue/3.5.46/`. Ensure PHP-FPM can read the application and write to `uploads/products/`; do not make the project or uploads executable.
5. Install a tested revision of the private POS adapter separately outside the document root, for example under `/opt/open-fest-pos/`. Set `POS_ADAPTER_PATH` to the adapter's absolute path in the private `.env`. The PHP-FPM and CLI users must be able to read it, but must not be able to modify it. Real POS and fiscal cash payments require this adapter; mock mode does not.
6. Continue with exactly one of the web-server scenarios below.

### Scenario A: Apache 2.4 + PostgreSQL

1. Install Apache, PHP-FPM and the required Apache modules (`alias`, `proxy`, `proxy_fcgi`, `rewrite`, `headers`, `ssl`). Adjust the PHP-FPM socket and certificate paths in `deploy/apache-production.conf.example`.
2. Install the example as the site's VirtualHost configuration, enable the site and reload Apache. The config redirects HTTP to HTTPS, maps `/` to `/frontend/`, and serves the staff UI at `/backbone`.
3. The application environment and PostgreSQL connection remain in `/etc/open-fest-shop/.env`; Apache does not contain database credentials.

### Scenario B: Nginx + PostgreSQL

1. Install Nginx, PHP-FPM and the PHP PostgreSQL extension. Adjust the PHP-FPM socket, project path and certificate paths in `deploy/nginx-production.conf.example`.
2. Install the example as the site's Nginx server configuration, validate it with `nginx -t`, then reload Nginx. It redirects HTTP to HTTPS, maps `/` to `/frontend/`, and serves the staff UI at `/backbone`.
3. The PHP-FPM pool must be able to read `/etc/open-fest-shop/.env`. Nginx does not contain database credentials.

### Finalize either scenario

1. Run `php tools/check_config.php` and `php tools/health_check.php` as a user that can read the private `.env`; both must pass.
2. Create the first admin: `STAFF_USERNAME=admin STAFF_ROLE=admin STAFF_PASSWORD='long-password' php tools/create_staff.php`.
3. Schedule the jobs below.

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
15 2 * * *  php /var/www/open-fest-shop/tools/backup_database.php
*/5 * * * * php /var/www/open-fest-shop/tools/send_order_notifications.php
30 3 * * 0  php /var/www/open-fest-shop/tools/purge_audit_log.php --apply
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
php tests/pos_adapter_loader_test.php
php tests/stage6_static_security_test.php
php tests/reservation_release_static_test.php
php tests/stage2_per_variant_fifo_unit_test.php
```

Automated static/unit checks do not replace browser, PostgreSQL, Apache/Nginx, POS or physical scanner acceptance tests.

## Database

`database/install.sql` is the single schema file for fresh installations and `database/verify_install.sql` checks it. Future schema changes are added as new numbered migration files that are also folded into `install.sql`.

## Vue version note

The source archive contains Vue 3.5.46. Existing deployments that have already upgraded to Vue 3.5.46 should preserve that directory and the corresponding script reference when deploying this package.

## Private and generated data

The real `/etc/open-fest-shop/.env`, database contents/backups and uploaded product photographs are intentionally excluded. Preserve these from the existing installation.
