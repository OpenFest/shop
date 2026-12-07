<?php
declare(strict_types=1);

$root = dirname(__DIR__);
foreach (['frontend/index.html', 'backend/api.php', 'backend/lib/order_mailer.php'] as $file) {
    $content = file_get_contents($root . '/' . $file);
    if ($content === false || preg_match('/гише/iu', $content)) {
        fwrite(STDERR, "FAIL: outdated desk wording in {$file} or file unreadable.\n");
        exit(1);
    }
}
echo "PASS: storefront, staff UI, API and emails use updated wording.\n";
