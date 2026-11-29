<?php
declare(strict_types=1);

$api = file_get_contents(__DIR__ . '/../backend/api.php');
$frontend = file_get_contents(__DIR__ . '/../frontend/index.html');
if ($api === false || $frontend === false) {
    fwrite(STDERR, "Unable to read Stage 2 FIFO source files.\n");
    exit(1);
}

$checks = [];
$checks['allocator selects pending lines ordered by variant, order and item'] =
    str_contains($api, 'ORDER BY oi.variant_id ASC, o.id ASC, oi.id ASC');
$checks['allocator delegates to pure per-variant FIFO planner'] =
    str_contains($api, 'buildVariantFifoAllocationPlan($lineStmt->fetchAll())');
$checks['global FIFO blocker helper removed'] =
    !str_contains($api, 'function getFifoBlockingOrder');
$checks['global stock-only queue rejection removed'] =
    !str_contains($api, 'Нови поръчки за продукти „Само налични количества“ временно не се приемат');
$checks['stock-only check still validates requested variant free stock'] =
    str_contains($api, "if (\$channel === 'preorder' && \$policy === 'stock_only')");
$checks['pickup readiness remains order-wide'] =
    str_contains($api, "'ready_for_pickup' => (int)(\$row['line_count'] ?? 0) > 0 && (int)(\$row['incomplete_lines'] ?? 0) === 0");
$checks['frontend no longer references a global FIFO blocker'] =
    !str_contains($frontend, 'fifoQueueBlocked') && !str_contains($frontend, 'fifo_queue_blocked');
$checks['frontend explains independent per-variant FIFO'] =
    str_contains($frontend, 'независима FIFO опашка');
$checks['FIFO helper is included by the API'] =
    str_contains($api, "require_once __DIR__ . '/lib/fifo_allocator.php';");
$checks['manual FIFO rebalance endpoint is admin-only'] =
    str_contains($api, "if (\$method === 'POST' && \$action === 'reallocate_fifo')") && str_contains(substr($api, strpos($api, "if (\$method === 'POST' && \$action === 'reallocate_fifo')"), 200), "requireStaff(['admin'])");
$checks['stock module exposes explicit FIFO rebalance action'] =
    str_contains($frontend, "@click=\"reallocateFifo\"") && str_contains($frontend, 'async reallocateFifo()');

$failed = 0;
foreach ($checks as $label => $passed) {
    echo ($passed ? '[PASS] ' : '[FAIL] ') . $label . PHP_EOL;
    if (!$passed) $failed++;
}
exit($failed === 0 ? 0 : 1);
