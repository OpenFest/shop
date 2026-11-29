# Changelog

## Unreleased — Pre-order identification
- Pre-orders stay anonymous: name and contact remain optional. Order number + pickup code identify the customer.
- Each pre-order gets a random 6-character pickup code (no look-alike characters), shown with a QR of the order number in a receipt modal after creation.
- Staff order list, order detail and search show/accept the pickup code.
- Upgrade: apply `database/009_stage9_pickup_code.sql` (verify with `database/verify_stage9.sql`). Old orders keep a NULL code.
- Added vendored `qrcode-generator` 2.0.4 (MIT), see `THIRD_PARTY_NOTICES.md`.

## v1.7.10

## Changed
- Removed the FIFO/backorder informational notice from the public storefront home page. Backend FIFO and backorder enforcement is unchanged.
- Removed the separate product-count/filter-status row above the storefront catalogue.
- The catalogue now begins level with the sticky cart, correcting the vertical alignment between the two columns.
- Product filtering, product cards, product details, cart behaviour and empty states remain unchanged.

## Upgrade
- Full project package; no database migration required.
- Preserve `/etc/preorder-shop/.env`, `uploads/products/`, and the deployed Vue 3.5.46 bundle/script reference.
