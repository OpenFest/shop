<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("Not found\n");
}

try {
    require_once dirname(__DIR__) . '/backend/bootstrap.php';
} catch (Throwable $error) {
    fwrite(STDERR, "Configuration loading failed: {$error->getMessage()}\n");
    exit(2);
}

require_once dirname(__DIR__) . '/backend/lib/pos_adapter.php';

$keys = [
    'DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASS', 'DB_BACKUP_USER', 'DB_BACKUP_PASS', 'DB_RESTORE_USER', 'DB_RESTORE_PASS',
    'APP_ENV', 'APP_SECRET', 'APP_TIMEZONE', 'POS_MODE', 'POS_ADAPTER_PATH', 'POS_JSONRPC_URL',
    'POS_OPERATOR_NUMBER', 'POS_CASH_DESK', 'POS_DEPARTMENT', 'POS_VAT',
];

fwrite(STDOUT, "Pre-order configuration check\n");
fwrite(STDOUT, "=============================\n");
$optionalFallbackKeys = ['DB_BACKUP_USER', 'DB_BACKUP_PASS', 'DB_RESTORE_USER', 'DB_RESTORE_PASS'];
foreach ($keys as $key) {
    $value = getenv($key);
    $present = $value !== false && ($key === 'DB_PASS' || trim($value) !== '');
    $state = $present ? 'configured' : (in_array($key, $optionalFallbackKeys, true) ? 'not set (uses DB_USER/DB_PASS fallback)' : 'MISSING');
    fwrite(STDOUT, sprintf("%-30s %s\n", $key, $state));
}

if (strtolower(trim((string)(getenv('POS_MODE') ?: 'jsonrpc'))) === 'jsonrpc') {
    try {
        loadPosAdapter();
        fwrite(STDOUT, "Private POS adapter          OK\n");
    } catch (GatewayNotConfiguredException $error) {
        fwrite(STDERR, "Private POS adapter          FAILED: {$error->getMessage()}\n");
        exit(1);
    }
}

$timezone = trim((string)(getenv('APP_TIMEZONE') ?: 'Europe/Sofia'));
try {
    new DateTimeZone($timezone);
    fwrite(STDOUT, "Timezone validation          OK\n");
} catch (Throwable) {
    fwrite(STDOUT, "Timezone validation          FAILED\n");
    exit(1);
}

$url = trim((string)(getenv('POS_JSONRPC_URL') ?: ''));
$parts = $url !== '' ? parse_url($url) : false;
if (is_array($parts) && isset($parts['scheme'], $parts['host']) && in_array(strtolower((string)$parts['scheme']), ['http', 'https'], true)) {
    fwrite(STDOUT, "POS URL format             OK\n");
} else {
    fwrite(STDOUT, "POS URL format             FAILED\n");
    exit(1);
}

if (!extension_loaded('pdo_pgsql')) {
    fwrite(STDOUT, "PDO PostgreSQL driver        MISSING\n");
    exit(1);
}

$dsn = sprintf(
    'pgsql:host=%s;port=%s;dbname=%s',
    getenv('DB_HOST') ?: '127.0.0.1',
    getenv('DB_PORT') ?: '5432',
    getenv('DB_NAME') ?: 'open_fest_shop'
);

try {
    new PDO($dsn, getenv('DB_USER') ?: 'postgres', getenv('DB_PASS') ?: '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 5,
    ]);
    fwrite(STDOUT, "PostgreSQL connection        OK\n");
} catch (Throwable $error) {
    fwrite(STDOUT, "PostgreSQL connection        FAILED\n");
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}

$appEnv = strtolower(trim((string)(getenv('APP_ENV') ?: 'production')));
if (!in_array($appEnv, ['production', 'staging'], true)) {
    fwrite(STDOUT, "APP_ENV value               FAILED (use production or staging)\n");
    exit(1);
}

$appSecret = (string)(getenv('APP_SECRET') ?: '');
if (strlen($appSecret) < 32 || str_starts_with($appSecret, 'REPLACE_')) {
    fwrite(STDOUT, "APP_SECRET minimum length   FAILED (need at least 32 bytes)\n");
    exit(1);
}
fwrite(STDOUT, "APP_SECRET length            OK (value hidden)\n");

foreach (['pdo_pgsql', 'curl', 'json', 'openssl'] as $extension) {
    if (!extension_loaded($extension)) {
        fwrite(STDOUT, "PHP extension {$extension}     MISSING\n");
        exit(1);
    }
}
fwrite(STDOUT, "Required PHP extensions      OK\n");

fwrite(STDOUT, "\nConfiguration is loaded. Secret values were not displayed.\n");
