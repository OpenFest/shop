<?php
declare(strict_types=1);

/**
 * Optional e-mail notifications for orders.
 *
 * Rows are queued in order_notifications inside the same transaction as the
 * status change and are sent after commit. A mail failure never affects orders,
 * stock or payments. Nothing is queued while MAIL_ENABLED is not 1.
 */

const ORDER_NOTIFICATION_KINDS = ['created', 'ready', 'paid', 'cancelled', 'new_order'];
const ORDER_NOTIFICATION_MAX_ATTEMPTS = 5;

function mailEnabled(): bool
{
    return trim((string)(getenv('MAIL_ENABLED') ?: '0')) === '1';
}

function validateOptionalEmail(mixed $value, string $field): string
{
    $email = trim((string)($value ?? ''));
    if ($email === '') return '';
    if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n,;<>]/', $email)) {
        throw new ApiException("Въведи валиден имейл в полето „{$field}“.", 422);
    }
    return $email;
}

function enqueueOrderNotification(PDO $pdo, int $orderId, string $kind, bool $skip = false): void
{
    if (!mailEnabled() || !in_array($kind, ORDER_NOTIFICATION_KINDS, true)) return;
    $stmt = $pdo->prepare("
        INSERT INTO order_notifications (order_id, kind, recipient, status)
        SELECT o.id, :kind, o.customer_email, :status
        FROM orders o
        WHERE o.id = :order_id AND o.customer_email IS NOT NULL AND o.customer_email <> ''
        ON CONFLICT (order_id, kind) DO NOTHING
    ");
    $stmt->execute([':kind' => $kind, ':status' => $skip ? 'skipped' : 'pending', ':order_id' => $orderId]);
    if (!$skip && $stmt->rowCount() > 0) $GLOBALS['ORDER_NOTIFICATIONS_QUEUED'] = true;
}

/** Queue an internal "new pre-order" message for the mailbox configured in Management. */
function enqueueStaffNewOrderNotification(PDO $pdo, int $orderId): void
{
    if (!mailEnabled()) return;
    $stmt = $pdo->prepare("
        INSERT INTO order_notifications (order_id, kind, recipient, status)
        SELECT o.id, 'new_order', s.order_notification_email, 'pending'
        FROM orders o
        CROSS JOIN store_settings s
        WHERE o.id = :order_id AND s.id = 1
          AND s.order_notification_email IS NOT NULL AND s.order_notification_email <> ''
        ON CONFLICT (order_id, kind) DO NOTHING
    ");
    $stmt->execute([':order_id' => $orderId]);
    if ($stmt->rowCount() > 0) $GLOBALS['ORDER_NOTIFICATIONS_QUEUED'] = true;
}

/** Queue "ready" for pre-orders that became fully reserved. Called after every FIFO allocation. */
function enqueueReadyNotifications(PDO $pdo): void
{
    if (!mailEnabled()) return;
    $stmt = $pdo->query("
        INSERT INTO order_notifications (order_id, kind, recipient)
        SELECT o.id, 'ready', o.customer_email
        FROM orders o
        WHERE o.channel = 'preorder' AND o.status = 'pending'
          AND o.customer_email IS NOT NULL AND o.customer_email <> ''
          AND EXISTS (SELECT 1 FROM order_notifications n WHERE n.order_id = o.id AND n.kind = 'created')
          AND NOT EXISTS (SELECT 1 FROM order_notifications n WHERE n.order_id = o.id AND n.kind = 'ready')
          AND EXISTS (SELECT 1 FROM order_items oi WHERE oi.order_id = o.id)
          AND NOT EXISTS (SELECT 1 FROM order_items oi WHERE oi.order_id = o.id AND oi.reserved_quantity < oi.quantity)
        ON CONFLICT (order_id, kind) DO NOTHING
    ");
    if ($stmt->rowCount() > 0) $GLOBALS['ORDER_NOTIFICATIONS_QUEUED'] = true;
}

function mailEncodeHeader(string $text): string
{
    return '=?UTF-8?B?' . base64_encode($text) . '?=';
}

function buildOrderNotificationMail(PDO $pdo, int $orderId, string $kind): ?array
{
    $stmt = $pdo->prepare('SELECT order_number, status, total_eur, pickup_code, customer_name, customer_contact, customer_email FROM orders WHERE id = :id');
    $stmt->execute([':id' => $orderId]);
    $order = $stmt->fetch();
    if (!$order) return null;

    $itemStmt = $pdo->prepare('SELECT product_name_snapshot, variant_label_snapshot, quantity, reserved_quantity, unit_price_eur FROM order_items WHERE order_id = :id ORDER BY id');
    $itemStmt->execute([':id' => $orderId]);
    $lines = [];
    $allReserved = true;
    foreach ($itemStmt->fetchAll() as $item) {
        $label = trim((string)$item['product_name_snapshot'] . ' ' . (string)$item['variant_label_snapshot']);
        $lines[] = '  • ' . $label . ' - ' . (int)$item['quantity'] . ' × ' . number_format((float)$item['unit_price_eur'], 2, '.', '') . ' €';
        if ((int)$item['reserved_quantity'] < (int)$item['quantity']) $allReserved = false;
    }

    $shop = trim((string)(getenv('MAIL_SHOP_NAME') ?: 'Магазин'));
    $number = (string)$order['order_number'];

    if ($kind === 'new_order') {
        // Internal message: the customer's pickup code is deliberately not included.
        $body = ["Нова резервация {$number}.", ''];
        $body[] = 'Клиент: ' . (trim((string)$order['customer_name']) !== '' ? $order['customer_name'] : '—');
        $body[] = 'Телефон/контакт: ' . (trim((string)$order['customer_contact']) !== '' ? $order['customer_contact'] : '—');
        $body[] = 'Имейл: ' . (trim((string)$order['customer_email']) !== '' ? $order['customer_email'] : '—');
        $body[] = 'Общо: ' . number_format((float)$order['total_eur'], 2, '.', '') . ' €';
        if ($lines) { $body[] = ''; $body[] = 'Артикули:'; array_push($body, ...$lines); }
        $body[] = '';
        $body[] = $shop;
        return ['subject' => "{$shop}: нова резервация {$number}", 'body' => implode("\r\n", $body)];
    }
    $intro = match ($kind) {
        'created' => $allReserved
            ? 'Резервацията Ви е приета и всички артикули са осигурени. Можете да платите и да получите поръчката на място.'
            : 'Резервацията Ви е приета. Част от артикулите очакват зареждане; ще получите ново съобщение, когато поръчката е готова за получаване.',
        'ready' => 'Поръчката Ви е готова за получаване. Всички артикули са осигурени и Ви очакват на място.',
        'paid' => 'Поръчката Ви е платена. Благодарим Ви!',
        'cancelled' => 'Поръчката Ви е отказана. Резервираните количества са освободени.',
        default => '',
    };
    $subject = match ($kind) {
        'created' => "{$shop}: приета резервация {$number}",
        'ready' => "{$shop}: поръчка {$number} е готова за получаване",
        'paid' => "{$shop}: поръчка {$number} е платена",
        'cancelled' => "{$shop}: поръчка {$number} е отказана",
        default => "{$shop}: поръчка {$number}",
    };

    $body = [];
    $name = trim((string)($order['customer_name'] ?? ''));
    $body[] = $name !== '' ? "Здравейте, {$name}!" : 'Здравейте!';
    $body[] = '';
    $body[] = $intro;
    $body[] = '';
    $body[] = "Номер на поръчка: {$number}";
    if (!empty($order['pickup_code'])) $body[] = 'Код за получаване: ' . $order['pickup_code'];
    $body[] = 'Общо: ' . number_format((float)$order['total_eur'], 2, '.', '') . ' €';
    if ($lines) { $body[] = ''; $body[] = 'Артикули:'; array_push($body, ...$lines); }
    if (in_array($kind, ['created', 'ready'], true)) {
        $body[] = '';
        $body[] = 'На място покажете номера на поръчката и кода за получаване.';
    }
    $body[] = '';
    $body[] = $shop;
    return ['subject' => $subject, 'body' => implode("\r\n", $body)];
}

function sendMailMessage(string $to, string $subject, string $body): void
{
    $from = trim((string)getenv('MAIL_FROM'));
    if (!filter_var($from, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('MAIL_FROM is not a valid e-mail address.');
    $fromName = trim((string)(getenv('MAIL_FROM_NAME') ?: getenv('MAIL_SHOP_NAME') ?: ''));
    $fromName = preg_replace('/[\r\n"<>]/', '', $fromName) ?? '';

    $headers = [
        'From: ' . ($fromName !== '' ? mailEncodeHeader($fromName) . " <{$from}>" : $from),
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: base64',
        'Auto-Submitted: auto-generated',
    ];
    $replyTo = trim((string)getenv('MAIL_REPLY_TO'));
    if ($replyTo !== '' && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) $headers[] = 'Reply-To: ' . $replyTo;

    $ok = mail($to, mailEncodeHeader($subject), chunk_split(base64_encode($body)), implode("\r\n", $headers), '-f' . $from);
    if (!$ok) throw new RuntimeException('mail() returned false.');
}

/** Send due notifications. Safe to call concurrently; each row is claimed with SKIP LOCKED. */
function dispatchOrderNotifications(PDO $pdo, int $limit = 20): array
{
    $result = ['sent' => 0, 'failed' => 0, 'retry' => 0];
    if (!mailEnabled()) return $result;

    $claim = $pdo->prepare("
        UPDATE order_notifications
        SET attempts = attempts + 1, next_attempt_at = NOW() + INTERVAL '10 minutes'
        WHERE id IN (
            SELECT id FROM order_notifications
            WHERE status = 'pending' AND next_attempt_at <= NOW() AND attempts < :max_attempts
            ORDER BY id LIMIT :lim FOR UPDATE SKIP LOCKED
        )
        RETURNING id, order_id, kind, recipient, attempts
    ");
    $claim->bindValue(':max_attempts', ORDER_NOTIFICATION_MAX_ATTEMPTS, PDO::PARAM_INT);
    $claim->bindValue(':lim', $limit, PDO::PARAM_INT);
    $claim->execute();
    $rows = $claim->fetchAll();

    $markSent = $pdo->prepare("UPDATE order_notifications SET status = 'sent', sent_at = NOW(), last_error = NULL WHERE id = :id");
    $markError = $pdo->prepare("UPDATE order_notifications SET last_error = :error, status = CASE WHEN attempts >= :max THEN 'failed' ELSE 'pending' END WHERE id = :id");

    foreach ($rows as $row) {
        try {
            $mail = buildOrderNotificationMail($pdo, (int)$row['order_id'], (string)$row['kind']);
            if (!$mail) throw new RuntimeException('Order not found.');
            sendMailMessage((string)$row['recipient'], $mail['subject'], $mail['body']);
            $markSent->execute([':id' => (int)$row['id']]);
            $result['sent']++;
        } catch (Throwable $error) {
            error_log('[Order mail] notification ' . $row['id'] . ': ' . $error->getMessage());
            $markError->bindValue(':error', substr($error->getMessage(), 0, 500));
            $markError->bindValue(':max', ORDER_NOTIFICATION_MAX_ATTEMPTS, PDO::PARAM_INT);
            $markError->bindValue(':id', (int)$row['id'], PDO::PARAM_INT);
            $markError->execute();
            ((int)$row['attempts'] >= ORDER_NOTIFICATION_MAX_ATTEMPTS) ? $result['failed']++ : $result['retry']++;
        }
    }
    return $result;
}

/** Called by jsonOut() after the response is sent, so mail latency never delays the customer. */
function dispatchQueuedNotificationsAfterResponse(): void
{
    if (empty($GLOBALS['ORDER_NOTIFICATIONS_QUEUED'])) return;
    $GLOBALS['ORDER_NOTIFICATIONS_QUEUED'] = false;
    try {
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
        @set_time_limit(60);
        dispatchOrderNotifications(db());
    } catch (Throwable $error) {
        error_log('[Order mail dispatch] ' . $error->getMessage());
    }
}
