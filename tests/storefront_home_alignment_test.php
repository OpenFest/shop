<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$html = file_get_contents($root . '/frontend/index.html');
$checks = [
    'OpenFest eye logo is shown with accessible text' => str_contains($html, 'src="./assets/openfest-eye.png" alt="OpenFest Bulgaria"')
        && is_file($root . '/frontend/assets/openfest-eye.png'),
    'OpenFest eye logo is used as the favicon' => str_contains($html, '<link rel="icon" type="image/png" sizes="192x192" href="./assets/openfest-eye.png" />')
        && is_file($root . '/frontend/assets/openfest-eye.png'),
    'storefront FIFO note is removed' => !str_contains($html, 'shop-fifo-note')
        && !str_contains($html, 'Наличностите се резервират по FIFO'),
    'storefront product-count line is removed' => !str_contains($html, 'shop-result-line')
        && !str_contains($html, 'Филтриран каталог'),
    'closed storefront centers its heading and bounded message' =>
        str_contains($html, 'class="shop-hero shop-hero-closed"')
        && str_contains($html, '.shop-hero-closed { text-align:center;')
        && str_contains($html, '.shop-hero-closed p { margin-inline:auto; }'),
    'preorder status remains in brand but is not duplicated in hero' =>
        str_contains($html, "preorderActive ? '● Pre-order АКТИВЕН' : '● Pre-order СПРЯН")
        && !str_contains($html, 'Pre-order е активен')
        && !str_contains($html, 'Pre-order е приключил'),
    'shop layout remains a two-column catalogue/cart layout' => str_contains($html, '.shop-layout { display:grid; grid-template-columns:minmax(0,1fr) minmax(310px,360px);'),
    'catalog begins directly inside the shop layout' => preg_match('/<div class="shop-layout">\s*<section class="shop-catalog">\s*<div v-if="loadingPublic"/', $html) === 1,
    'catalog filtering remains active' => str_contains($html, 'v-for="p in filteredStoreProducts"'),
    'empty catalog state remains available' => str_contains($html, 'filteredStoreProducts.length===0'),
    'storefront cart remains present' => str_contains($html, 'class="shop-cart"'),
    'frontend version is 1.8.12' => str_contains($html, 'content="1.8.12"') && str_contains($html, "appVersion: '1.8.12'"),
];
$failed = 0;
foreach ($checks as $name => $passed) {
    echo ($passed ? '[PASS] ' : '[FAIL] ') . $name . PHP_EOL;
    if (!$passed) $failed++;
}
echo sprintf("%d checks, %d failed\n", count($checks), $failed);
exit($failed ? 1 : 0);
