# Barcode visibility setting — acceptance tests

1. Apply `database/008_stage8_barcode_visibility.sql` once.
2. Log in as admin and open **Менажиране**.
3. Confirm **Показвай баркодове на гише** is enabled by default.
4. Open **Гише** and confirm each variant row shows its Code 128 barcode.
5. Return to **Менажиране**, disable barcode visibility and save (the preference saves immediately).
6. Return to **Гише**: barcode images should disappear and variant rows should use the freed horizontal space without an empty barcode column.
7. Scan an externally printed SKU label while the barcode images are hidden. The correct variant must still be added to the desk cart.
8. Reload `/backbone`; the hidden preference must persist.
9. Re-enable the setting; on-screen barcodes must return.
10. Log in as cashier. The cashier must not see **Менажиране** and direct POST requests to `update_variant_barcode_visibility` must return HTTP 403.
11. Check the admin audit log for `settings.variant_barcodes_visibility_changed` events; no unrelated stock/order/payment data should be modified.
