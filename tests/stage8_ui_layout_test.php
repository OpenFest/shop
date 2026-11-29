<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$html = file_get_contents($root . '/frontend/index.html');
$api = file_get_contents($root . '/backend/api.php');
if ($html === false || $api === false) {
    fwrite(STDERR, "Unable to read Stage 8 sources.\n");
    exit(1);
}

$ordersStart = strpos($html, '<!-- Модул: Поръчки -->');
$ordersEnd = strpos($html, '<!-- Модул: Каталог -->', $ordersStart === false ? 0 : $ordersStart);
$orders = ($ordersStart !== false && $ordersEnd !== false) ? substr($html, $ordersStart, $ordersEnd - $ordersStart) : '';

$checks = [
    'frontend version is 1.7.10' => str_contains($html, '<meta name="app-version" content="1.7.10"'),
    'backend version is 1.7.10' => str_contains($api, "const APP_VERSION = '1.7.10';"),
    'shop product images use contain instead of cover' => preg_match('/\.shop-product-image img\s*\{[^}]*object-fit:contain/s', $html) === 1,
    'shop product image canvas is white and unframed' => preg_match('/\.shop-product-image\s*\{[^}]*border:0[^}]*background:#fff/s', $html) === 1,
    'product hover no longer zooms artwork' => preg_match('/\.shop-product-card:hover \.shop-product-image img\s*\{[^}]*transform:none/s', $html) === 1,
    'cart thumbnails do not crop product images' => preg_match('/\.shop-cart-item img\s*\{[^}]*object-fit:contain/s', $html) === 1,
    'detail gallery thumbnails do not crop product images' => preg_match('/\.shop-gallery-thumb img\s*\{[^}]*object-fit:contain/s', $html) === 1,
    'orders table has separate detail/refusal and payment headers' => str_contains($orders, '<th>Детайли / отказ</th><th>Плащане</th>'),
    'details and cancel are in the first action column' => preg_match('/<td>\s*<div class="order-action-stack">\s*<button[^>]*openOrderDetail\(o\.id\)[\s\S]*?cancelOrder\(o\.id\)/', $orders) === 1,
    'cash and POS are in the second action column' => preg_match('/<td>\s*<div class="order-action-stack">\s*<template v-if="o\.status===\'pending\'[\s\S]*?payOrder\(o\.id,\'cash\'\)[\s\S]*?payOrder\(o\.id,\'pos_terminal\'\)/', $orders) === 1,
    'pending unknown/processing payment remains blocked from repeat actions' => str_contains($orders, "!['processing','initiated','unknown'].includes(o.latest_payment?.status)"),
    'preorder readiness still disables premature cash and POS payment' => substr_count($orders, "o.channel==='preorder' && !o.ready_for_pickup") >= 2,
    'orders table has its own responsive horizontal layout width' => str_contains($html, '.orders-table { min-width:1080px; }'),
];

$failed = [];
foreach ($checks as $label => $ok) {
    echo ($ok ? '[PASS] ' : '[FAIL] ') . $label . PHP_EOL;
    if (!$ok) $failed[] = $label;
}
if ($failed) {
    fwrite(STDERR, count($failed) . " Stage 8 UI regression check(s) failed.\n");
    exit(1);
}
echo count($checks) . " Stage 8 UI regression checks passed.\n";
