<?php
declare(strict_types=1);
require_once __DIR__ . '/../backend/lib/fifo_allocator.php';

function assertSameValue(mixed $expected, mixed $actual, string $label): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, "[FAIL] {$label}: expected " . var_export($expected, true) . ', got ' . var_export($actual, true) . PHP_EOL);
        exit(1);
    }
    echo "[PASS] {$label}" . PHP_EOL;
}

// Scenario A: an older Socks backorder does not block T-shirts or Hoodies.
$lines = [
    ['item_id'=>1,'order_id'=>1,'order_number'=>'PRE-001','variant_id'=>10,'quantity'=>12,'reserved_quantity'=>0,'on_hand_qty'=>0,'reserved_qty'=>0],
    ['item_id'=>2,'order_id'=>2,'order_number'=>'PRE-002','variant_id'=>20,'quantity'=>5,'reserved_quantity'=>0,'on_hand_qty'=>5,'reserved_qty'=>0],
    ['item_id'=>3,'order_id'=>3,'order_number'=>'PRE-003','variant_id'=>30,'quantity'=>6,'reserved_quantity'=>0,'on_hand_qty'=>6,'reserved_qty'=>0],
];
$plan = buildVariantFifoAllocationPlan($lines);
$alloc = [];
foreach ($plan['lines'] as $line) $alloc[$line['variant_id']] = $line['allocate_quantity'];
assertSameValue(0, $alloc[10], 'Socks remains backordered');
assertSameValue(5, $alloc[20], 'T-shirt receives its available stock');
assertSameValue(6, $alloc[30], 'Hoodie receives its available stock');
assertSameValue(11, $plan['allocated_quantity'], 'Unrelated variants are allocated despite Socks backlog');
assertSameValue(1, $plan['pending_lines'], 'Only the Socks line remains pending');

// Scenario B: FIFO is preserved within one variant only.
$sameSku = [
    ['item_id'=>2,'order_id'=>2,'order_number'=>'PRE-002','variant_id'=>10,'quantity'=>3,'reserved_quantity'=>0,'on_hand_qty'=>10,'reserved_qty'=>0],
    ['item_id'=>1,'order_id'=>1,'order_number'=>'PRE-001','variant_id'=>10,'quantity'=>12,'reserved_quantity'=>0,'on_hand_qty'=>10,'reserved_qty'=>0],
];
$plan = buildVariantFifoAllocationPlan($sameSku);
$alloc = [];
foreach ($plan['lines'] as $line) $alloc[$line['order_number']] = $line['allocate_quantity'];
assertSameValue(10, $alloc['PRE-001'], 'Older order receives stock first for the same SKU');
assertSameValue(0, $alloc['PRE-002'], 'Newer order cannot jump ahead within the same SKU');

// Scenario C: mixed order lines are allocated independently; whole order has pending line.
$mixed = [
    ['item_id'=>1,'order_id'=>1,'order_number'=>'PRE-010','variant_id'=>10,'quantity'=>2,'reserved_quantity'=>0,'on_hand_qty'=>0,'reserved_qty'=>0],
    ['item_id'=>2,'order_id'=>1,'order_number'=>'PRE-010','variant_id'=>20,'quantity'=>1,'reserved_quantity'=>0,'on_hand_qty'=>5,'reserved_qty'=>0],
];
$plan = buildVariantFifoAllocationPlan($mixed);
$alloc = [];
foreach ($plan['lines'] as $line) $alloc[$line['variant_id']] = $line['allocate_quantity'];
assertSameValue(0, $alloc[10], 'Backorder line remains unreserved');
assertSameValue(1, $alloc[20], 'In-stock line in the same order is reserved');
assertSameValue(1, $plan['pending_lines'], 'Order contains one pending line until the backorder arrives');

// Scenario D: one variant queue does not consume availability belonging to another.
$plan = buildVariantFifoAllocationPlan([
    ['item_id'=>1,'order_id'=>1,'order_number'=>'PRE-020','variant_id'=>5,'quantity'=>4,'reserved_quantity'=>0,'on_hand_qty'=>2,'reserved_qty'=>0],
    ['item_id'=>2,'order_id'=>1,'order_number'=>'PRE-020','variant_id'=>6,'quantity'=>2,'reserved_quantity'=>0,'on_hand_qty'=>2,'reserved_qty'=>0],
]);
$alloc = [];
foreach ($plan['lines'] as $line) $alloc[$line['variant_id']] = $line['allocate_quantity'];
assertSameValue(2, $alloc[5], 'Variant 5 allocates only its own available quantity');
assertSameValue(2, $alloc[6], 'Variant 6 still allocates its own available quantity');

echo "All per-variant FIFO unit tests passed." . PHP_EOL;
