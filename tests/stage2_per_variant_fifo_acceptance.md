# Stage 2 acceptance - independent FIFO per variant (v1.6.4)

## Required behaviour

FIFO queues are independent per `product_variants.id` (SKU/variant). Within each variant, pending Pre-order order lines are served in ascending `orders.id`, then `order_items.id`.

An order may have some fully reserved lines and some backordered lines. It is not ready for pickup/payment until every order line is fully reserved. An incomplete line must not block allocation or new orders for unrelated variants.

## Scenario A - unrelated backorder does not block in-stock products

Initial state:

| Variant | `on_hand_qty` | `reserved_qty` | Free | Policy |
|---|---:|---:|---:|---|
| Socks | 0 | 0 | 0 | backorder |
| T-shirt | 5 | 0 | 5 | stock_only |
| Hoodie | 6 | 0 | 6 | stock_only |

1. Create an older Pre-order for 12 Socks.
2. Confirm the order has 12 unreserved Socks and remains pending.
3. Create a Pre-order for 5 T-shirts. It must be accepted and all 5 reserved.
4. Create a Pre-order for 6 Hoodies. It must be accepted and all 6 reserved.
5. Socks remains backordered by 12; this does not affect the T-shirt or Hoodie orders.

Expected: T-shirt and Hoodie orders are ready for pickup; Socks order is not.

## Scenario B - FIFO within the same variant

1. Create older Socks order for 12 while Socks stock is 0.
2. Create newer Socks order for 3 while Socks stock is 0.
3. Restock 10 Socks.
4. Confirm the older order receives 10 reservations and the newer order receives 0.
5. Restock 5 more Socks.
6. Confirm the older order receives its remaining 2 first, then the newer order receives 3.

Expected: no newer Socks order jumps ahead of an older Socks order.

## Scenario C - mixed multi-item order

1. Create one Pre-order containing 2 Socks (backorder policy) and 1 T-shirt (stock_only, at least 1 free).
2. Confirm the T-shirt line is reserved immediately while the Socks line remains backordered.
3. Confirm the whole order remains not ready for pickup.
4. Restock enough Socks to cover the older Socks demand.
5. Confirm the order becomes ready only after its Socks line is fully reserved.

## Scenario D - stock_only is constrained by its own variant

1. Create a backorder for Socks.
2. Confirm an unrelated in-stock T-shirt can still be ordered.
3. Try to order more T-shirts than its free stock.

Expected: only the T-shirt request is rejected for insufficient T-shirt availability.

## Scenario E - release/cancellation and payment flows

1. Cancel a pending order with partially reserved variant lines.
2. Confirm only those variant reservations are released.
3. Confirm the released quantities are allocated to the next pending order for the same variant, not another SKU.
4. Confirm an order cannot be paid until all its lines are fully reserved.
5. Confirm unknown POS payment reconciliation behaviour remains unchanged.

## Scenario F - rebalance existing orders after upgrade

1. Deploy v1.6.4 and sign in as Admin.
2. Open **Склад** and click **Преразпредели чакащи Pre-order**.
3. Confirm previously unallocated T-shirt/Hoodie quantities receive reservations despite older Socks backorders.
4. Confirm the action is unavailable in the cashier interface and the API returns HTTP 403 to a cashier.
5. Run it again; no additional units should be allocated unless new stock or new pending orders have appeared.
