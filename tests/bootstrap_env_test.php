<?php
declare(strict_types=1);

$temporaryDirectory = sys_get_temp_dir() . '/preorder-bootstrap-test-' . bin2hex(random_bytes(6));
if (!mkdir($temporaryDirectory, 0700, true)) {
    throw new RuntimeException('Could not create temporary test directory.');
}
$envPath = $temporaryDirectory . '/application.env';
file_put_contents($envPath, "APP_TIMEZONE=Europe/Sofia\nMYPOS_MODE=jsonrpc\nPREORDER_BOOTSTRAP_TEST=loaded\n");
chmod($envPath, 0640);
putenv('PREORDER_ENV_FILE=' . $envPath);

try {
    require_once dirname(__DIR__) . '/backend/bootstrap.php';

    $checks = [
        getenv('APP_TIMEZONE') === 'Europe/Sofia',
        getenv('MYPOS_MODE') === 'jsonrpc',
        getenv('PREORDER_BOOTSTRAP_TEST') === 'loaded',
        date_default_timezone_get() === 'Europe/Sofia',
    ];

    foreach ($checks as $index => $passed) {
        if (!$passed) {
            throw new RuntimeException('Bootstrap environment integration check #' . ($index + 1) . ' failed.');
        }
    }

    echo "PASS: bootstrap loads the private .env file before application code.\n";
    echo "PASS: PHP timezone is configured from APP_TIMEZONE.\n";
} finally {
    putenv('PREORDER_ENV_FILE');
    putenv('APP_TIMEZONE');
    putenv('MYPOS_MODE');
    putenv('PREORDER_BOOTSTRAP_TEST');
    unset($_ENV['APP_TIMEZONE'], $_ENV['MYPOS_MODE'], $_ENV['PREORDER_BOOTSTRAP_TEST']);
    unset($_SERVER['APP_TIMEZONE'], $_SERVER['MYPOS_MODE'], $_SERVER['PREORDER_BOOTSTRAP_TEST']);
    @unlink($envPath);
    @rmdir($temporaryDirectory);
}
