<?php
declare(strict_types=1);

$api = file_get_contents(__DIR__ . '/../backend/api.php');
if (!is_string($api)) {
    fwrite(STDERR, "Cannot read backend/api.php\n");
    exit(1);
}

$start = strpos($api, 'function releaseDeskCheckoutReservation(');
$end = strpos($api, 'function completeApprovedPayment(', $start === false ? 0 : $start);
if ($start === false || $end === false) {
    fwrite(STDERR, "Reservation release function not found\n");
    exit(1);
}
$function = substr($api, $start, $end - $start);
$checks = [
    'line release uses RETURNING' => str_contains($function, 'RETURNING id, variant_id, reserved_quantity'),
    'variant release uses RETURNING' => str_contains($function, 'RETURNING id, reserved_qty'),
    'line update is scoped to order' => str_contains($function, 'AND order_id = :order_id'),
    'negative reservation guard exists' => str_contains($function, 'reserved_quantity >= :minimum_quantity'),
    'aggregate reservation guard exists' => str_contains($function, 'reserved_qty >= :minimum_quantity'),
    'diagnostic request id is exposed' => str_contains($function, "['request_id' => \$requestId]"),
    'no brittle rowCount check remains in release helper' => !str_contains($function, '->rowCount('),
    'movement is written after both counters' => strpos($function, '$movement->execute(') > strpos($function, '$releasedVariant = $releaseVariant->fetch'),
];

$failed = [];
foreach ($checks as $name => $passed) {
    echo ($passed ? '[PASS] ' : '[FAIL] ') . $name . PHP_EOL;
    if (!$passed) $failed[] = $name;
}
if ($failed) exit(1);
echo 'All reservation release static checks passed.' . PHP_EOL;
