<?php
declare(strict_types=1);

$path = __DIR__ . '/../frontend/index.html';
$html = file_get_contents($path);
if ($html === false) {
    fwrite(STDERR, "FAIL: cannot read frontend/index.html\n");
    exit(1);
}
$checks = [
    'version bumped to 1.8.12' => str_contains($html, 'content="1.8.12"') && str_contains($html, "appVersion: '1.8.12'"),
    'desk cart panel has sticky class' => (bool) preg_match('/<section class="card desk-cart-sticky">\s*<div class="desk-cart-summary">.*?Сметка на гише/s', $html),
    'sticky top matches storefront cart' => (bool) preg_match('/\.shop-cart\s*\{\s*position:sticky;\s*top:14px;\s*\}/', $html) && (bool) preg_match('/\.desk-cart-sticky\s*\{\s*position:sticky;\s*top:14px;\s*align-self:start;\s*\}/', $html),
    'sticky disabled when desk layout becomes one column' => (bool) preg_match('/@media\s*\(max-width:880px\)\s*\{[\s\S]*?\.desk-cart-sticky\s*\{\s*position:static;\s*\}/', $html),
    'desk cart remains next to desk products in grid' => (bool) preg_match('/<div v-else-if="internalTab === \'desk\'">.*?<div class="grid">.*?<section class="card">.*?<section class="card desk-cart-sticky">/s', $html),
];
$failed = 0;
foreach ($checks as $name => $ok) {
    echo ($ok ? 'PASS' : 'FAIL') . ': ' . $name . PHP_EOL;
    if (!$ok) $failed++;
}
exit($failed === 0 ? 0 : 1);
