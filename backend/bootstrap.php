<?php
declare(strict_types=1);

/**
 * Application bootstrap. Loads private configuration before DB/POS code runs.
 *
 * Default private configuration path: /etc/open-fest-shop/.env
 * To use another absolute path, set PREORDER_ENV_FILE in the server process
 * or change the default below. The file must remain outside DOCUMENT_ROOT.
 */

require_once __DIR__ . '/config/env_loader.php';

$envFile = getenv('PREORDER_ENV_FILE');
if ($envFile === false || trim($envFile) === '') {
    $envFile = '/etc/open-fest-shop/.env';
}

preorderLoadEnvFile((string)$envFile);

// Respect the application timezone at PHP level as well as in SQL report queries.
$timezone = trim((string)(getenv('APP_TIMEZONE') ?: 'Europe/Sofia'));
try {
    new DateTimeZone($timezone);
} catch (Throwable) {
    throw new RuntimeException('APP_TIMEZONE is not a valid IANA timezone.');
}
date_default_timezone_set($timezone);

// Production must never render PHP warnings/notices into API responses.
if (strtolower(trim((string)(getenv('APP_ENV') ?: 'production'))) === 'production') {
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
}
