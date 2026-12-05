<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$frontend = file_get_contents($root . '/frontend/index.html');
$api = file_get_contents($root . '/backend/api.php');
$schema = file_get_contents($root . '/database/install.sql');
$migration = file_get_contents($root . '/database/012_storefront_availability.sql');
$verification = file_get_contents($root . '/database/verify_install.sql');

$checks = [
    'fresh schema enables storefront by default' =>
        str_contains($schema, 'storefront_enabled BOOLEAN NOT NULL DEFAULT TRUE'),
    'upgrade migration adds the same setting' =>
        str_contains($migration, 'ADD COLUMN IF NOT EXISTS storefront_enabled BOOLEAN NOT NULL DEFAULT TRUE'),
    'install verification checks the persisted setting' =>
        str_contains($verification, "'store_settings', 'storefront_enabled'")
        && str_contains($verification, "'storefront_enabled is BOOLEAN NOT NULL default TRUE'"),
    'public bootstrap returns storefront availability' =>
        str_contains($api, "'storefront_enabled' => pgBool(\$settings['storefront_enabled'] ?? true)"),
    'public status endpoint supports live storefront updates' =>
        str_contains($api, "\$action === 'storefront_status'")
        && str_contains($frontend, "this.apiRequest('storefront_status')")
        && str_contains($frontend, 'window.setInterval'),
    'management context returns storefront availability' =>
        str_contains($api, 'SELECT preorder_active, storefront_enabled, show_variant_barcodes, order_notification_email FROM store_settings WHERE id = 1'),
    'storefront toggle is admin-only and persisted' =>
        str_contains($api, "\$action === 'update_storefront_availability'")
        && str_contains($api, "requireStaff(['admin'])")
        && str_contains($api, 'UPDATE store_settings SET storefront_enabled = :enabled'),
    'paused storefront blocks new public reservations' =>
        str_contains($api, "throw new ApiException('Магазинът временно не приема онлайн поръчки.")
        && str_contains($api, "SELECT preorder_active, storefront_enabled FROM store_settings WHERE id = 1 FOR SHARE"),
    'management includes availability control and storefront notice' =>
        str_contains($frontend, 'updateStorefrontAvailability(!storefrontEnabled)')
        && str_contains($frontend, 'Магазинът скоро се завръща')
        && str_contains($frontend, 'v-if="mode === \'storefront\' && !storefrontEnabled"'),
    'frontend and backend versions match' =>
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
