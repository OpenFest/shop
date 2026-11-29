<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$api = file_get_contents($root . '/backend/api.php');
$html = file_get_contents($root . '/frontend/index.html');
$sql = file_get_contents($root . '/database/009_stage9_pickup_code.sql');
$checks = [
    'migration adds column' => str_contains($sql, 'ADD COLUMN IF NOT EXISTS pickup_code'),
    'migration adds partial unique index' => str_contains($sql, 'uq_orders_pickup_code') && str_contains($sql, 'WHERE pickup_code IS NOT NULL'),
    'api generates code without look-alikes' => str_contains($api, "ABCDEFGHJKMNPQRSTUVWXYZ23456789") && str_contains($api, 'random_int'),
    'api requires phone for preorder' => str_contains($api, "validatePhone(\$input['customer_contact']"),
    'api inserts code' => str_contains($api, ':pickup_code'),
    'api returns code on create' => str_contains($api, "\$state['pickup_code']"),
    'api searches code' => str_contains($api, ':q10'),
    'html loads local qr lib' => str_contains($html, './vendor/qrcode-generator/2.0.4/qrcode.js') && is_file($root . '/frontend/vendor/qrcode-generator/2.0.4/qrcode.js'),
    'html shows receipt modal' => str_contains($html, 'v-if="pickupReceipt"') && str_contains($html, 'qrDataUri(data.order_number)'),
    'html fields required' => str_contains($html, 'Име (задължително)') && str_contains($html, 'Телефон (задължително)'),
    'staff sees code' => str_contains($html, 'o.pickup_code') && str_contains($html, 'orderDetail.order.pickup_code'),
];
$failed = array_keys(array_filter($checks, fn($ok) => !$ok));
if ($failed) { fwrite(STDERR, "FAIL: " . implode('; ', $failed) . "\n"); exit(1); }
echo "preorder pickup code static test passed\n";
