# Stage 7 acceptance tests — v1.6.0

Run on staging after migrations 001–007 have been applied and Apache upload permissions are configured.

## Storefront

- [ ] Public storefront displays an image-card grid rather than a long flat product list.
- [ ] Search matches product name, category, description, SKU and variant label.
- [ ] Category filter shows only the selected category and can be reset to all categories.
- [ ] Selecting a product opens its details, including full description and gallery.
- [ ] Gallery thumbnails change the main image.
- [ ] Variant choices show the correct SKU, price and availability/backorder message.
- [ ] Inactive products and inactive variants do not appear in the public storefront.
- [ ] A stock-only variant cannot be added above its remaining free quantity.
- [ ] Backorder variants remain orderable when their free physical stock is zero, provided the product and variant allow Pre-order.
- [ ] FIFO blocking prevents additional stock-only reservations while preserving the agreed backorder behaviour.
- [ ] Cart quantities can be increased/decreased and items removed.
- [ ] Submitting a reservation still uses server-side price and inventory data; tampering with browser values cannot change the stored price or reserve unavailable stock.
- [ ] Customer name/contact remain optional.

## Product management (admin)

- [ ] Admin can search and list active and inactive products.
- [ ] Admin can edit name, category, short description, full description, stock policy, active state, featured state and display order.
- [ ] Admin can add an image by HTTP/HTTPS URL.
- [ ] Admin can upload JPEG, PNG and WebP up to 5 MB.
- [ ] A file with a misleading extension or non-image content is rejected.
- [ ] SVG is rejected.
- [ ] Maximum 12 images per product is enforced by the backend.
- [ ] Admin can choose a primary image and public catalogue reflects it.
- [ ] Deleting a non-primary image preserves the existing primary image.
- [ ] Deleting the primary image selects the next image; deleting the last image clears the product cover.
- [ ] Admin can edit variant SKU, label, price, Pre-order permission, activation and display order.
- [ ] Price changes apply to new orders only; existing order line prices remain unchanged.
- [ ] Deactivating a product/variant hides it from new customer orders without breaking existing pending orders.
- [ ] Cashier cannot access product catalogue editing or its API endpoints.

## Historical integrity

- [ ] Existing order items have non-null product/variant/SKU snapshots after migration.
- [ ] Rename a product and variant and change SKU/price; an older order still shows its original name, variant label, SKU and unit price.
- [ ] The fiscal receipt for an older pending order uses the historical order-line names/SKU and stored unit price.
- [ ] New orders capture the current product/variant/SKU and current price at order creation.

## Inventory and payments regression

- [ ] Product editing does not directly change physical or reserved stock quantities.
- [ ] Stock restock still invokes the per-variant FIFO allocator.
- [ ] Existing orders can be cancelled and their reserved quantities released.
- [ ] Existing cash and myPOS payment flows still complete correctly.
- [ ] No new image/catalog action creates or modifies a payment record.
- [ ] Product/variant deactivation does not hard-delete rows referenced by order_items or stock_movements.


## Visual patch 1.6.1

- [ ] New-product detailed-description textarea spans the available form width and appears above the primary-image URL field.
- [ ] Editing-product detailed-description textarea uses the same full-width styling.
- [ ] Textarea has readable line-height, consistent padding/border/focus styling, a useful minimum height and vertical resize.
- [ ] Pre-order cart remove action is visually distinct, fully readable and does not overflow or inherit the compact +/- button dimensions.
- [ ] Desk-cart remove action is visually distinct from quantity controls.
- [ ] Cart controls remain usable at desktop and mobile widths.
- [ ] No change to cart quantities, order submission, pricing, stock reservation or payment behaviour.


## Role scope patch 1.6.2

See `role_access_acceptance.md` for the cashier/admin role matrix and direct endpoint access checks. Run `php tests/role_access_regression_test.php` for static role enforcement regression checks.
