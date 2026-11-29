<?php
declare(strict_types=1);
$html = file_get_contents(__DIR__ . '/../frontend/index.html');
if ($html === false) { throw new RuntimeException('Cannot read frontend/index.html'); }
$checks = [
    'local Code 128 script' => str_contains($html, '<script src="./js/code128.js"></script>'),
    'local keyboard-wedge normalizer' => str_contains($html, '<script src="./js/keyboard_wedge.js"></script>'),
    'barcode shown for desk variants' => str_contains($html, 'class="desk-barcode-wrap"'),
    'barcode generated from SKU' => str_contains($html, 'barcodeDataUri(v.sku)'),
    'scan hint visible' => str_contains($html, 'Сканирай баркода'),
    'button label has no plus' => str_contains($html, '>Добави</button>'),
    'scanner input capture method exists' => str_contains($html, 'captureDeskScannerKey(event)'),
    'scanner handler is global' => str_contains($html, 'document.addEventListener(\'keydown\', this.handleGlobalKeydown)'),
    'scanner exact-SKU lookup' => str_contains($html, 'this.addDeskBySku(scanned)'),
    'keyboard layout normalization is used' => str_contains($html, 'PreorderKeyboardWedge?.character(event)'),
    'search input keeps Enter handler' => str_contains($html, '@keydown.enter.prevent="handleDeskSearchEnter"'),
    'scanner is restricted to desk module' => str_contains($html, "this.internalTab !== 'desk'"),
    'modal prevents scan capture' => str_contains($html, 'if (dialogOpen) { this.deskScanBuffer ='),
];
foreach ($checks as $name => $ok) {
    if (!$ok) { fwrite(STDERR, "FAIL: {$name}\n"); exit(1); }
}
echo count($checks) . " barcode/scanner static checks passed\n";
