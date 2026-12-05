# Package contents - v1.8.12 full project

Complete Open Fest Shop with public storefront, private `/backbone` staff entry, Vue frontend, local Code 128-B SVG renderer optimized for screen scanning, cashier keyboard-wedge scan-to-cart behaviour, admin-controlled storefront availability and barcode visibility, PHP API, separately deployed private POS adapter integration, protected `.env` loader/template, SQL migrations 001–012 and verification scripts, Apache and Nginx production deployment examples for PostgreSQL, staff/backup/restore/health/audit-purge/order-notification tools (cron setup: see README, "Command-line tools and scheduled jobs"), product upload protections, documentation and regression/acceptance tests.

Stage 8.10 removes the informational FIFO/backorder banner and the visible-product-count/filter-status row from the customer-facing storefront. The catalogue now starts level with the sticky cart. Search, category filtering and all store/business behaviour are unchanged. No database migration is required.

The source archive contains Vue 3.5.46. Existing deployments upgraded manually to Vue 3.5.46 must preserve `frontend/vendor/vue/3.5.46/` and its `index.html` script reference, as documented in README.

Intentionally excluded: the real `/etc/open-fest-shop/.env`, database backups/data and uploaded product photos.
