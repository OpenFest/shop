# Desk cart sticky acceptance - v1.7.5

1. Open `/backbone` and sign in as an admin or cashier.
2. Open **Гише** on a desktop-sized viewport wider than 880px.
3. Scroll the product list vertically. The **Сметка на гише** panel should remain pinned 14px from the top of the viewport while it is within its grid container.
4. Add several products and change quantities. The sticky behaviour must not change cart totals or checkout actions.
5. Scroll to the end of the product list. The cart should stop at the bottom boundary of its grid row/container and must not overlap the following module.
6. Resize to 880px or narrower. The Desk grid becomes one column and the cart must return to normal document flow (`position: static`).
7. Confirm that F2, order confirmation, cash payment, myPOS payment, and FIFO inventory behaviour remain unchanged.

## Expected CSS behaviour
- Desktop: `.desk-cart-sticky { position: sticky; top: 14px; align-self: start; }`
- At 880px and below: `.desk-cart-sticky { position: static; }`
