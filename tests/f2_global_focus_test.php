<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$html = file_get_contents($root . '/frontend/index.html');
$api = file_get_contents($root . '/backend/api.php');
if ($html === false || $api === false) {
    fwrite(STDERR, "Unable to read project sources.\n");
    exit(1);
}

$start = strpos($html, '    handleGlobalKeydown(event) {');
$end = strpos($html, '    clearDeskCart()', $start === false ? 0 : $start);
$handler = ($start !== false && $end !== false) ? substr($html, $start, $end - $start) : '';

$checks = [
    'frontend version is 1.8.12' => str_contains($html, '<meta name="app-version" content="1.8.12"'),
    'backend version is 1.8.12' => str_contains($api, "const APP_VERSION = '1.8.12';"),
    'F2 handler is global to authenticated internal mode' => str_contains($handler, "event.key === 'F2' && this.authenticated && this.mode === 'desk' && !event.repeat"),
    'F2 no longer requires the Desk tab to already be active' => !str_contains($handler, "this.internalTab === 'desk') { event.preventDefault(); this.focusDeskSearch();"),
    'F2 prevents browser default behaviour' => str_contains($handler, 'event.preventDefault();'),
    'F2 switches to Desk from another internal tab' => str_contains($handler, "else this.switchInternalTab('desk');"),
    'F2 focuses search when already on Desk' => str_contains($handler, "if (this.internalTab === 'desk') this.focusDeskSearch();"),
    'F2 respects role access to Desk' => str_contains($handler, "this.canAccessInternalTab('desk')"),
    'F2 does not navigate behind open dialogs/editors' => str_contains($handler, 'const dialogOpen = this.confirmationOpen || this.orderDetailOpen || !!this.selectedProduct || this.productEditorOpen;'),
    'F2 does not repeat while key is held down' => str_contains($handler, '!event.repeat'),
    'shortcut hint appears in internal navigation' => str_contains($html, 'F2 → Търсене в рецепция'),
    'global keyboard listener remains mounted and unmounted correctly' => str_contains($html, "document.addEventListener('keydown', this.handleGlobalKeydown);") && str_contains($html, "document.removeEventListener('keydown', this.handleGlobalKeydown);"),
];

$failed = [];
foreach ($checks as $label => $ok) {
    echo ($ok ? '[PASS] ' : '[FAIL] ') . $label . PHP_EOL;
    if (!$ok) $failed[] = $label;
}
if ($failed) {
    fwrite(STDERR, count($failed) . " F2 global-focus regression check(s) failed.\n");
    exit(1);
}
echo count($checks) . " F2 global-focus regression checks passed.\n";
