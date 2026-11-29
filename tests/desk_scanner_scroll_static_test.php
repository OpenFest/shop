<?php
declare(strict_types=1);
$html = file_get_contents(__DIR__ . '/../frontend/index.html');
$start = strpos($html, 'captureDeskScannerKey(event)');
$end = strpos($html, 'focusDeskSearch()', $start ?: 0);
$handler = $start !== false && $end !== false ? substr($html, $start, $end - $start) : '';
$checks = [
    'global scanner adds SKU without requesting a refocus' => str_contains($handler, 'this.addDeskBySku(scanned);'),
    'SKU lookup helper has no refocus parameter' => str_contains($html, 'addDeskBySku(rawSku) {') && !str_contains($html, 'addDeskBySku(rawSku, refocus'),
    'SKU lookup helper never focuses search' => (function () use ($html): bool {
        $start = strpos($html, 'addDeskBySku(rawSku) {');
        $end = strpos($html, 'captureDeskScannerKey(event)', $start ?: 0);
        $method = $start !== false && $end !== false ? substr($html, $start, $end - $start) : '';
        return $method !== '' && !str_contains($method, 'focusDeskSearch');
    })(),
    'focus helper remains available for F2/manual navigation' => str_contains($html, 'focusDeskSearch() { this.$nextTick(() => { this.$refs.deskSearchInput?.focus(); }); }'),
    'global document keydown listener remains registered' => str_contains($html, "document.addEventListener('keydown', this.handleGlobalKeydown)"),
];
foreach ($checks as $name => $passed) {
    echo ($passed ? '[PASS] ' : '[FAIL] ') . $name . PHP_EOL;
}
if (in_array(false, $checks, true)) exit(1);
echo count($checks) . " scanner scroll static checks passed" . PHP_EOL;
