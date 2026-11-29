<?php
declare(strict_types=1);

/**
 * Build a deterministic per-variant FIFO reservation plan.
 *
 * Each input row represents one pending Pre-order line and must contain:
 * item_id, order_id, order_number, variant_id, quantity, reserved_quantity,
 * on_hand_qty, and reserved_qty.
 *
 * The queue is independent per variant/SKU. Lines within a variant are served
 * by order_id, then item_id. An incomplete line never blocks another variant.
 *
 * This function performs no database writes; callers apply the returned plan
 * inside the inventory transaction.
 */
function buildVariantFifoAllocationPlan(array $lines): array
{
    usort($lines, static function (array $a, array $b): int {
        return ((int)$a['variant_id'] <=> (int)$b['variant_id'])
            ?: ((int)$a['order_id'] <=> (int)$b['order_id'])
            ?: ((int)$a['item_id'] <=> (int)$b['item_id']);
    });

    $availableByVariant = [];
    $plannedLines = [];
    $allocatedQuantity = 0;
    $processedLines = 0;
    $pendingLines = 0;
    $pendingVariants = [];

    foreach ($lines as $line) {
        $variantId = (int)$line['variant_id'];
        if (!array_key_exists($variantId, $availableByVariant)) {
            $availableByVariant[$variantId] = max(
                0,
                (int)$line['on_hand_qty'] - (int)$line['reserved_qty']
            );
        }

        $quantity = (int)$line['quantity'];
        $alreadyReserved = (int)$line['reserved_quantity'];
        $needed = max(0, $quantity - $alreadyReserved);
        $allocate = min($needed, $availableByVariant[$variantId]);

        $plannedLines[] = $line + ['allocate_quantity' => $allocate];
        $availableByVariant[$variantId] -= $allocate;
        $allocatedQuantity += $allocate;

        if ($alreadyReserved + $allocate < $quantity) {
            $pendingLines++;
            $pendingVariants[$variantId] = true;
        } else {
            $processedLines++;
        }
    }

    return [
        'lines' => $plannedLines,
        'processed_lines' => $processedLines,
        'allocated_quantity' => $allocatedQuantity,
        'pending_lines' => $pendingLines,
        'pending_variants' => count($pendingVariants),
    ];
}
