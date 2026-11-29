<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$frontend = file_get_contents($root . '/frontend/index.html');
$api = file_get_contents($root . '/backend/api.php');
$migration = file_get_contents($root . '/database/007_stage7_storefront_catalog.sql');
$verify = file_get_contents($root . '/database/verify_stage7.sql');
$adminUpdateRoute = <<<'CODE'
if ($method === 'POST' && $action === 'update_product') {
        $staff = requireStaff(['admin']);
CODE;
$adminUploadRoute = <<<'CODE'
if ($method === 'POST' && $action === 'upload_product_image') {
        $staff = requireStaff(['admin']);
CODE;
$orderSnapshotBinding = <<<'CODE'
':product_name' => $item['product_name_snapshot']
CODE;

$checks = [
    'Version metadata is current' => str_contains($frontend, "appVersion: '1.7.10'") && str_contains($api, "const APP_VERSION = '1.7.10'"),
    'Storefront uses a responsive product-card grid' => str_contains($frontend, 'shop-product-grid') && str_contains($frontend, 'shop-product-card'),
    'Storefront has product detail and gallery' => str_contains($frontend, 'selectedProduct') && str_contains($frontend, 'shop-gallery-thumbs') && str_contains($frontend, 'selectedProductImage'),
    'Storefront allows variant selection' => str_contains($frontend, 'shop-variant-option') && str_contains($frontend, 'selectProductVariant'),
    'Storefront quantity is limited by current remaining stock' => str_contains($frontend, 'selectedVariantMaxAddQuantity') && str_contains($frontend, 'nextQuantity > available'),
    'Product editor updates product fields' => str_contains($frontend, 'saveProduct') && str_contains($api, 'function updateProduct(PDO $pdo, array $input): array') && str_contains($api, $adminUpdateRoute),
    'Variant editor updates per-variant price' => str_contains($frontend, 'saveVariant') && str_contains($api, 'SET sku = :sku, label = :label, price_eur = :price'),
    'Product gallery supports uploads and URL images' => str_contains($frontend, 'uploadProductImages') && str_contains($frontend, "add_product_image") && str_contains($api, 'move_uploaded_file'),
    'Image uploads validate actual image MIME and size' => str_contains($api, "'image/jpeg' => 'jpg'") && str_contains($api, "'image/png' => 'png'") && str_contains($api, "'image/webp' => 'webp'") && str_contains($api, '5 * 1024 * 1024'),
    'Product editing endpoints are admin-only' => str_contains($api, $adminUpdateRoute) && str_contains($api, $adminUploadRoute),
    'Migration creates multi-image product gallery' => str_contains($migration, 'CREATE TABLE IF NOT EXISTS product_images') && str_contains($migration, 'uq_product_images_one_primary'),
    'Migration preserves historical order-line names and SKU' => str_contains($migration, 'product_name_snapshot') && str_contains($migration, 'variant_label_snapshot') && str_contains($migration, 'sku_snapshot'),
    'New order lines save product/variant/SKU snapshots' => str_contains($api, 'product_name_snapshot, variant_label_snapshot, sku_snapshot') && str_contains($api, $orderSnapshotBinding),
    'Order history and fiscal receipts read saved snapshots' => str_contains($api, 'COALESCE(oi.product_name_snapshot, p.name) AS product_name') && str_contains($api, 'COALESCE(oi.sku_snapshot, v.sku) AS sku'),
    'Verification SQL checks snapshot completeness' => str_contains($verify, 'incomplete_order_line_snapshots'),
    'Uploads directory denies script extensions' => is_file($root . '/uploads/products/.htaccess') && str_contains((string)file_get_contents($root . '/uploads/products/.htaccess'), 'Require all denied'),
];

$failed = false;
foreach ($checks as $label => $passed) {
    echo ($passed ? 'PASS: ' : 'FAIL: ') . $label . PHP_EOL;
    if (!$passed) $failed = true;
}

if ($failed) {
    fwrite(STDERR, "Stage 7 static tests failed." . PHP_EOL);
    exit(1);
}

echo "All Stage 7 static tests passed." . PHP_EOL;
