# Barcode / scanner acceptance — v1.8.10

1. Open `/backbone`, sign in as cashier or admin, and open **Гише**.
2. Confirm every variant row shows a Code 128 barcode generated from that exact variant SKU. The barcode area is fixed-height and does not create an extra text row.
3. Scan a SKU with a keyboard-wedge USB/Bluetooth scanner configured to send **Enter** after the scanned value. The matching variant is added to the desk cart without clicking **Добави**.
4. Scan the same SKU again. Its cart quantity increments by one, subject to available stock.
5. Scan a SKU with no available stock (or already fully present in the cart). The existing stock validation rejects the extra unit and shows the normal error message.
6. Scan an unknown SKU. The application shows the exact-SKU-not-found message and does not change the cart.
7. Click **Добави**. It still adds one unit using the same stock validation.
8. Press F2 to focus the cashier search field. Scan while that field is focused; the matching SKU should be added and the search input remains focused.
9. Move focus to a non-editable control or product row near the bottom of the Desk module and scan. The global keyboard-wedge capture should add the item without moving focus or scrolling the page to the search field.
10. While remaining near the bottom of a long product list, scan at least five different variants consecutively without clicking or pressing F2 between scans. The page must remain at the same scroll position, and all scans must be added.
11. Open a confirmation/order/product dialog and scan; the global scanner must not add anything or navigate behind the dialog.
12. Switch to another internal tab. Scanning must not add Desk items there. Return to Desk and scan again.
13. Test a short SKU, a SKU containing hyphens, and a lowercase SKU. The barcode reader must return the exact original SKU (case is normalized only for lookup).
14. Press F2 manually. It must still intentionally focus the search field and can scroll the page to it.

Scanner setup: keyboard-wedge mode, suffix `Enter`, no prefix/symbology identifier. Physical-key mapping handles typical US-position SKU keys when the Bulgarian keyboard layout is active. Scanners that send `Tab` or another suffix need to be configured to send Enter for this implementation.
