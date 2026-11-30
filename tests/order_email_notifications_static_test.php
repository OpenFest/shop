<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$api = file_get_contents($root . '/backend/api.php');
$mailer = file_get_contents($root . '/backend/lib/order_mailer.php');
$html = file_get_contents($root . '/frontend/index.html');
$sql = file_get_contents($root . '/database/010_stage10_email_notifications.sql');
$checks = [
    'migration adds email column and outbox' => str_contains($sql, 'ADD COLUMN IF NOT EXISTS customer_email') && str_contains($sql, 'CREATE TABLE IF NOT EXISTS order_notifications'),
    'one notification per order and kind' => str_contains($sql, 'UNIQUE (order_id, kind)'),
    'api loads mailer and dispatches after response' => str_contains($api, "lib/order_mailer.php") && str_contains($api, 'dispatchQueuedNotificationsAfterResponse();'),
    'email validated and stored for preorders only' => str_contains($api, "\$channel === 'preorder' ? validateOptionalEmail("),
    'created/paid/cancelled are queued' => str_contains($api, "enqueueOrderNotification(\$pdo, \$orderId, 'created')") && str_contains($api, "'paid')") && str_contains($api, "'cancelled')"),
    'ready queued after FIFO allocation' => str_contains($api, 'enqueueReadyNotifications($pdo);'),
    'nothing queued when mail disabled' => str_contains($mailer, 'if (!mailEnabled()') && str_contains($mailer, "'MAIL_ENABLED'"),
    'header injection blocked' => str_contains($mailer, '[\r\n,;<>]'),
    'claims rows with SKIP LOCKED and retries' => str_contains($mailer, 'FOR UPDATE SKIP LOCKED') && str_contains($mailer, 'ORDER_NOTIFICATION_MAX_ATTEMPTS'),
    'cron tool exists' => is_file($root . '/tools/send_order_notifications.php'),
    'form has separate phone and email' => str_contains($html, 'id="customer-phone"') && str_contains($html, 'id="customer-email"'),
    'warning when no email and no phone' => str_contains($html, '!hasCustomerContact') && str_contains($html, 'pickupReceipt.no_contact'),
    'staff mailbox is admin-only and queued for preorders' => str_contains($api, "'update_order_notification_email'") && str_contains($api, 'enqueueStaffNewOrderNotification($pdo, $orderId);') && str_contains($mailer, "'new_order'"),
    'staff mail omits pickup code' => (bool)preg_match("/if \\(\\\$kind === 'new_order'\\).*?return \\[/s", $mailer) && !str_contains(substr($mailer, strpos($mailer, "if (\$kind === 'new_order')"), 900), 'pickup_code'),
    'env example documents mail' => str_contains(file_get_contents($root . '/config/.env.example'), 'MAIL_ENABLED=0'),
];
$failed = array_keys(array_filter($checks, fn($ok) => !$ok));
if ($failed) { fwrite(STDERR, 'FAIL: ' . implode('; ', $failed) . "\n"); exit(1); }
echo "order email notifications static test passed\n";
