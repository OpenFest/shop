# Changelog

Each entry corresponds to a git tag `vX.Y.Z`. Keep `VERSION`, `APP_VERSION` (backend/api.php) and the `app-version` meta (frontend/index.html) in sync.

## v1.8.12 - Public storefront availability
- Management: admins can pause the public shop, replacing the catalog with a short message and preventing new online orders; staff operations remain available.
- Upgrade: apply `database/012_storefront_availability.sql`.

## v1.8.11 - Main mailbox for new pre-orders
- Management: admin sets a main mailbox (`update_order_notification_email`); every new pre-order sends it an internal e-mail with customer, contact, items and total (the pickup code is not included). Empty value disables it. Queued in the same outbox, so it needs `MAIL_ENABLED=1` and the existing cron/dispatch.
- Removed migrations 001–011 and `verify_stage*.sql`; `install.sql` and `verify_install.sql` replace them. Static tests now read `install.sql`.
- Fresh installs: new single `database/install.sql` (final schema of migrations 001–011) with a combined `database/verify_install.sql`.
- Upgrade: apply `database/011_stage11_staff_order_mailbox.sql` (verify with `verify_stage11.sql`).

## v1.8.10 - Login after logout
- Fixed: after logout the fresh CSRF token was cleared in the UI, so the next login failed with "Сесията е невалидна или е изтекла" until the page was reloaded. The token is kept, with an `auth_status` fallback.
- Upgrade: no migration.

## v1.8.9 - Bulk cancel and cleanup of legacy values
- Management: admin-only "Откажи всички чакащи" (`cancel_all_pending_orders`). Each order is cancelled through `cancelOrder`; orders with an unfinished payment are skipped and counted. Audited as `order.bulk_cancelled`.
- Management: the barcode visibility control is now a button, like the Pre-order control.
- Removed the unused order status `fulfilled` and payment method `bank` (legacy leftovers) from the API, UI, migration `003`, verify script and tests.
- Upgrade: no migration for new deployments. A database that already ran the old `003` keeps `bank` in the `payments.payment_method` constraint (harmless; the API no longer accepts it).

## v1.8.8 - Documentation of tools and crons
- README: fresh-deployment checklist, table of CLI tools, example crontab. Version history reconciled.
- Upgrade: no migration. Add the cron jobs (backup, `send_order_notifications.php`, `purge_audit_log.php --apply`).

## v1.8.7 - Optional customer e-mail notifications
- Optional e-mail (separate from phone). Mails for: reservation accepted, ready for pickup, paid, cancelled. Queued in `order_notifications` in the same transaction as the change and sent after the response; failures never affect orders.
- Enable with `MAIL_ENABLED=1`, `MAIL_FROM`, `MAIL_SHOP_NAME`; retry with cron `php tools/send_order_notifications.php`.
- Warnings on the Pre-order form, confirmation dialog and receipt when neither e-mail nor phone is given.
- Upgrade: apply `database/010_stage10_email_notifications.sql` (verify with `verify_stage10.sql`).

## v1.8.6, v1.8.5 - Vue bundle update
- Vue bundle at `frontend/vendor/vue/3.5.46/` updated and its references adjusted.

## v1.8.4 - Order detail layout
- All `.detail-cell` values share one font; the status pill and pickup code no longer pick up the label style.

## v1.8.3 - F3 order search shortcut
- F3 opens Orders and focuses the search from any staff tab (scan the QR or type the code).

## v1.8.2 - 6-digit pickup codes
- Pickup codes are digits only.

## v1.8.1 - Anonymous pre-orders
- Name and contact stay optional; order number + pickup code identify the customer.

## v1.8.0 - Pickup code and QR
- Each Pre-order gets a random pickup code, shown with a QR of the order number in a receipt modal; staff list, detail and search show/accept the code.
- Added vendored `qrcode-generator` 2.0.4 (MIT), see `THIRD_PARTY_NOTICES.md`.
- Upgrade: apply `database/009_stage9_pickup_code.sql` (verify with `verify_stage9.sql`). Old orders keep a NULL code.

## v1.7.12 - Audit purge tool
- `tools/purge_audit_log.php` (dry run by default; `--apply` deletes). Purges logins, POS chatter, image and FIFO-rebalance events; financial events are kept forever. Uses `AUDIT_RETENTION_DAYS`.

## v1.7.11 - Post-review fixes
- POS call: 240 s PHP time limit, `ignore_user_abort`, session lock released before the 180 s gateway call.
- `cancelOrder` zeroes `order_items.reserved_quantity`.
- Stale FIFO static test corrected. Local git repository introduced.

## v1.7.10

## Changed
- Removed the FIFO/backorder informational notice from the public storefront home page. Backend FIFO and backorder enforcement is unchanged.
- Removed the separate product-count/filter-status row above the storefront catalogue.
- The catalogue now begins level with the sticky cart, correcting the vertical alignment between the two columns.
- Product filtering, product cards, product details, cart behaviour and empty states remain unchanged.

## Upgrade
- Full project package; no database migration required.
- Preserve `/etc/open-fest-shop/.env`, `uploads/products/`, and the deployed Vue 3.5.46 bundle/script reference.
