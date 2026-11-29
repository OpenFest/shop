<?php
declare(strict_types=1);

$html = file_get_contents(dirname(__DIR__) . '/frontend/index.html');
$checks = [
    'F3 handler is global to authenticated internal mode' => str_contains($html, "event.key === 'F3' && this.authenticated && this.mode === 'desk' && !event.repeat"),
    'F3 respects role access and open dialogs' => str_contains($html, "this.canAccessInternalTab('orders')"),
    'F3 focuses and selects the order search' => str_contains($html, 'input.focus(); input.select();') && str_contains($html, 'ref="orderSearchInput"'),
    'F3 hint is shown' => str_contains($html, 'F3 → Търсене на поръчка'),
];
$failed = array_keys(array_filter($checks, fn($ok) => !$ok));
if ($failed) { fwrite(STDERR, 'FAIL: ' . implode('; ', $failed) . "\n"); exit(1); }
echo "F3 order focus static test passed\n";
