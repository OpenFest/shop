<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$frontend = file_get_contents($root . '/frontend/index.html');
$api = file_get_contents($root . '/backend/api.php');
$migration = file_get_contents($root . '/database/install.sql');

$checks = [
    'install schema adds persistent setting with enabled default' =>
        str_contains($migration, 'show_variant_barcodes BOOLEAN NOT NULL DEFAULT TRUE'),
    'staff context reads stored setting' =>
        str_contains($api, 'SELECT preorder_active, storefront_enabled, show_variant_barcodes, order_notification_email FROM store_settings WHERE id = 1'),
    'staff context returns setting as boolean' =>
        str_contains($api, "'show_variant_barcodes' => pgBool(\$settings['show_variant_barcodes'] ?? true)"),
    'update endpoint requires admin role' =>
        str_contains(substr($api, strpos($api, "\$action === 'update_variant_barcode_visibility'"), 900), "requireStaff(['admin'])"),
    'setting update is persisted and returned' =>
        str_contains($api, 'UPDATE store_settings SET show_variant_barcodes = :visible, updated_at = NOW() WHERE id = 1 RETURNING show_variant_barcodes'),
    'setting changes are audited' =>
        str_contains($api, 'settings.variant_barcodes_visibility_changed'),
    'management contains administrator toggle' =>
        str_contains($frontend, 'updateVariantBarcodeVisibility(!showVariantBarcodes)'),
    'barcode is rendered conditionally' =>
        str_contains($frontend, '<div v-if="showVariantBarcodes" class="desk-barcode-wrap"'),
    'staff context applies saved barcode visibility' =>
        (function () use ($frontend): bool {
            $start = strpos($frontend, 'async loadStaffData()');
            $end = strpos($frontend, 'async loadCatalogProducts()', $start ?: 0);
            $staffLoader = $start !== false && $end !== false ? substr($frontend, $start, $end - $start) : '';
            return str_contains($staffLoader, 'this.showVariantBarcodes = data.show_variant_barcodes !== false;');
        })(),
    'row grid collapses when barcode is hidden' =>
        str_contains($frontend, 'desk-variant-row-no-barcode'),
    'scanner remains independent from visual preference' =>
        (function () use ($frontend): bool {
            $start = strpos($frontend, 'captureDeskScannerKey(event)');
            $end = strpos($frontend, 'focusDeskSearch()', $start ?: 0);
            $scannerMethod = $start !== false && $end !== false ? substr($frontend, $start, $end - $start) : '';
            return str_contains($scannerMethod, 'this.addDeskBySku(scanned)')
                && !str_contains($scannerMethod, 'showVariantBarcodes');
        })(),
    'application version is bumped' =>
        str_contains($api, "const APP_VERSION = '1.8.12';")
        && str_contains($frontend, "appVersion: '1.8.12'"),
];

$failed = 0;
foreach ($checks as $name => $passed) {
    echo ($passed ? '[PASS] ' : '[FAIL] ') . $name . PHP_EOL;
    if (!$passed) $failed++;
}
echo count($checks) . ' checks, ' . $failed . ' failures.' . PHP_EOL;
exit($failed === 0 ? 0 : 1);
