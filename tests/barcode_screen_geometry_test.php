<?php
declare(strict_types=1);
$root = dirname(__DIR__);
$html = file_get_contents($root . '/frontend/index.html');
$js = file_get_contents($root . '/frontend/js/code128.js');
$checks = [
    'barcode is not stretched to 100 percent' => !str_contains($html, '.desk-variant-barcode { display:block; width:100%;'),
    'barcode image keeps intrinsic width' => str_contains($html, '.desk-variant-barcode { display:block; width:auto; height:42px;'),
    'barcode column reserves computed width' => str_contains($html, 'minmax(var(--barcode-required-width,484px),2.4fr)'),
    'template supplies SKU-specific width' => str_contains($html, "'--barcode-required-width': barcodePixelWidth(v.sku) + 'px'"),
    'renderer sets intrinsic SVG width' => str_contains($js, 'width="${metrics.width}" height="${SVG_HEIGHT}"'),
    'renderer uses crisp edges' => str_contains($js, 'shape-rendering="crispEdges"'),
    'renderer uses pure black bars' => str_contains($js, 'fill="#000"'),
    'mobile barcode is not squeezed into fixed 124px slot' => !str_contains($html, 'grid-template-columns:minmax(0,1fr) 124px'),
];
$failed = [];
foreach ($checks as $name => $ok) {
    echo ($ok ? '[PASS] ' : '[FAIL] ') . $name . PHP_EOL;
    if (!$ok) $failed[] = $name;
}
if ($failed) exit(1);
echo count($checks) . " barcode screen geometry checks passed" . PHP_EOL;
