<?php
declare(strict_types=1);

/**
 * Sends queued order e-mails that were not delivered right after the request
 * (mail server down, retry after 10 minutes, up to 5 attempts).
 * Run from cron, e.g.: * /5 * * * * php /var/www/html/tools/send_order_notifications.php
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit("Not found\n"); }

require_once __DIR__ . '/../backend/bootstrap.php';

if (!function_exists('db')) {
    // api.php cannot be included (it handles HTTP); open the connection directly.
    $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', getenv('DB_HOST') ?: '127.0.0.1', getenv('DB_PORT') ?: '5432', getenv('DB_NAME') ?: 'open_fest_shop');
    $pdo = new PDO($dsn, getenv('DB_USER') ?: 'postgres', getenv('DB_PASS') ?: '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}

final class ApiException extends RuntimeException {}
require_once __DIR__ . '/../backend/lib/order_mailer.php';

if (!mailEnabled()) { fwrite(STDERR, "MAIL_ENABLED is not 1; nothing to do.\n"); exit(0); }
$result = dispatchOrderNotifications($pdo, 100);
echo sprintf("sent=%d retry=%d failed=%d\n", $result['sent'], $result['retry'], $result['failed']);
