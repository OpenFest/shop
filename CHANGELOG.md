# Changelog — v1.7.10

## Changed
- Removed the FIFO/backorder informational notice from the public storefront home page. Backend FIFO and backorder enforcement is unchanged.
- Removed the separate product-count/filter-status row above the storefront catalogue.
- The catalogue now begins level with the sticky cart, correcting the vertical alignment between the two columns.
- Product filtering, product cards, product details, cart behaviour and empty states remain unchanged.

## Upgrade
- Full project package; no database migration required.
- Preserve `/etc/preorder-shop/.env`, `uploads/products/`, and the deployed Vue 3.5.46 bundle/script reference.
