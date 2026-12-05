<?php
declare(strict_types=1);

$sql = file_get_contents(dirname(__DIR__) . '/database/install.sql');
if ($sql === false) {
    throw new RuntimeException('Cannot read the installation schema.');
}

preg_match_all('/^\s*CREATE\s+(?:UNIQUE\s+)?INDEX\s+([a-z_][a-z0-9_]*)/mi', $sql, $matches);
$indexes = array_map('strtolower', $matches[1]);
if (count($indexes) !== count(array_unique($indexes))) {
    fwrite(STDERR, "FAIL: installation schema contains duplicate index names.\n");
    exit(1);
}
if (preg_match("/CREATE INDEX idx_payments_pos_receipt\\s+ON payments \\(z_number, receipt_number\\)\\s+WHERE provider = 'pos'/i", $sql) !== 1) {
    fwrite(STDERR, "FAIL: POS receipt index is missing or has the wrong provider.\n");
    exit(1);
}
echo "PASS: index names are unique and the POS receipt index targets the correct provider.\n";
