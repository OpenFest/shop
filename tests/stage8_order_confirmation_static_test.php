<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$html = file_get_contents($root . '/frontend/index.html');
$api = file_get_contents($root . '/backend/api.php');
$checks = [
    'desk product thumbnails are rendered' => str_contains($html, 'class="desk-product-thumb" :src="productCover(p)"'),
    'desk cart thumbnails are rendered' => str_contains($html, 'class="desk-cart-thumb" :src="item.image_url'),
    'order details render item thumbnails' => str_contains($html, 'class="order-detail-thumb" :src="item.image_url'),
    'order confirmation dialog exists' => str_contains($html, 'v-if="confirmationOpen"'),
    'confirmation dialog displays item SKU and variant' => str_contains($html, 'SKU: {{ item.sku }}'),
    'confirmation dialog displays quantities and line amounts' => str_contains($html, '{{ item.quantity }} × {{ money(item.price_eur) }}'),
    'confirmation dialog displays customer fields for preorder' => str_contains($html, 'customerContact || \'Не е посочен\''),
    'confirmation action is separate from opening preview' => str_contains($html, 'async confirmOrderSubmission()'),
    'initial submit action opens preview only' => str_contains($html, 'this.confirmationOpen = true;'),
    'actual order API call remains in execution method' => str_contains($html, "this.apiRequest('create_order'"),
    'backend includes primary gallery image fallback' => str_contains($api, 'AS product_image_url') && str_contains($api, 'pi.is_primary DESC'),
    'backend attaches image_url to order item payload' => str_contains($api, "'image_url' => \$item['product_image_url']"),
    'version updated' => str_contains($html, "appVersion: '1.8.12'") && str_contains($api, "const APP_VERSION = '1.8.12';"),
];
$failed = 0;
foreach ($checks as $label => $passed) {
    echo ($passed ? '[PASS] ' : '[FAIL] ') . $label . PHP_EOL;
    if (!$passed) $failed++;
}
exit($failed === 0 ? 0 : 1);
