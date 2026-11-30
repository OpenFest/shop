# Stage 8 UI acceptance - v1.7.1

## Storefront product imagery

1. Open the customer Pre-order storefront on desktop and mobile.
2. Confirm product photographs are shown in full without cropping (including tall apparel photos and wide product photos).
3. Confirm white-background product photos blend into the white image canvas without a grey image frame.
4. Confirm hovering a product card does not zoom/crop the artwork.
5. Open product details and confirm the main image and gallery thumbnails show the full product image.
6. Add a product to the cart and confirm the cart thumbnail is also uncropped.

## Orders actions

1. Open the Orders module as Admin and as Cashier.
2. Confirm the table has separate action columns: “Детайли / отказ” and “Плащане”.
3. Confirm “Детайли” and “Откажи” are stacked in the first action column.
4. Confirm “Кеш” and “POS” are stacked in the second action column.
5. Confirm only pending orders without an active/unknown payment attempt show the payment and cancellation actions.
6. Confirm a pending Pre-order that is not fully reserved still has disabled Cash/POS buttons and an available cancellation action.
7. Confirm pending orders with `processing`, `initiated` or `unknown` latest payment do not expose repeat payment or cancellation actions.
8. Confirm paid/cancelled orders show Details and no payment actions.
9. On narrow screens, confirm the table remains horizontally scrollable and the two action columns remain distinct.

## Compatibility

- No SQL migration.
- No `.env` changes.
- No payment, FIFO, stock, access-control or order business logic changes.


## v1.7.1 additions
- See `stage8_order_confirmation_acceptance.md` for desk/order thumbnails and pre-submit confirmation review.
