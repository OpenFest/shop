# Stage 8.1 — Order visuals and confirmation review

## Desk workflow thumbnails
- [ ] Each product in the fast-sale list shows a compact thumbnail.
- [ ] The image uses `contain`; white-background product photography is not cropped.
- [ ] Desk cart rows show the selected product thumbnail, SKU, variant, quantity and line total.
- [ ] Missing/broken product images fall back to the placeholder without breaking the row.

## Order detail thumbnails
- [ ] Open an existing order with multiple product lines.
- [ ] Each line shows the primary product gallery image (or legacy `products.image_url`).
- [ ] Variant label, SKU, reserved/backordered quantity and historical unit price remain unchanged.
- [ ] Product with no image shows the fallback placeholder.

## Pre-order confirmation review
- [ ] Click “Потвърди резервацията”; no API request is sent yet.
- [ ] Review dialog lists every item, image, variant, SKU, quantity, unit price and line total.
- [ ] Dialog shows customer name/contact, total item count and final total.
- [ ] Backorder products display a clear notice that some quantities may wait for future stock.
- [ ] “Назад към редакция” closes the dialog without changing the cart.
- [ ] Final confirmation sends exactly one `create_order` request.
- [ ] On API error, the cart remains available for correction/retry.

## Desk sale confirmation review
- [ ] Click “Приключи продажбата на гише”; no payment starts before the review is confirmed.
- [ ] Review dialog lists images, product names, variants, SKUs, quantities, unit prices and totals.
- [ ] Selected payment method (cash/myPOS) is displayed.
- [ ] myPOS warning clearly states that the terminal operation starts only after final confirmation.
- [ ] Final confirmation starts exactly one order/payment attempt.
- [ ] Existing unknown/processing payment safeguards remain in effect.

## Responsive/accessibility checks
- [ ] Review dialog is usable at desktop, tablet and 375px viewport widths.
- [ ] Modal closes with Escape and its close/back buttons.
- [ ] Buttons are keyboard focusable and have descriptive labels.
