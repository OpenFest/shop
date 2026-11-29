<?php
declare(strict_types=1);

$frontend = __DIR__ . '/../frontend/index.html';
$html = file_get_contents($frontend);
if ($html === false) {
    fwrite(STDERR, "Unable to read frontend index.html\n");
    exit(1);
}

$checks = [
    'version metadata updated' => str_contains($html, 'content="1.7.10"'),
    'textarea full-width form-control styling' => preg_match('/input,select,textarea\s*\{[^}]*width:100%/s', $html) === 1,
    'textarea rendered as block' => preg_match('/textarea\s*\{[^}]*display:block/s', $html) === 1,
    'textarea vertical resize enabled' => preg_match('/textarea\s*\{[^}]*resize:vertical/s', $html) === 1,
    'labels rendered as block' => preg_match('/label\s*\{[^}]*display:block/s', $html) === 1,
    'storefront remove action uses dedicated class' => str_contains($html, 'class="shop-cart-remove"'),
    'storefront remove action is outside quantity control' => preg_match('/<div class="shop-cart-quantity">.*?<\/div>\s*<button[^>]*class="shop-cart-remove"/s', $html) === 1,
    'remove action no longer uses link-button styling' => preg_match('/class="link-button"[^>]*removeCartItem\([\'\"]preorder/s', $html) !== 1,
    'desk cart remove action has dedicated destructive style' => str_contains($html, 'class="quantity-remove"'),
];

$failed = [];
foreach ($checks as $label => $passed) {
    echo ($passed ? '[PASS] ' : '[FAIL] ') . $label . PHP_EOL;
    if (!$passed) $failed[] = $label;
}

if ($failed) {
    fwrite(STDERR, count($failed) . " UI regression check(s) failed.\n");
    exit(1);
}

echo count($checks) . " UI regression checks passed.\n";
