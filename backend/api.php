<?php
declare(strict_types=1);

/**
 * Open Fest Shop API
 * Version: 1.8.12 - see CHANGELOG.md
 *
 * Stage 2 inventory model:
 * on_hand_qty = physical stock; reserved_qty = stock allocated to pending
 * Pre-orders; available_qty = generated on_hand_qty - reserved_qty.
 * Backordered quantity is derived from pending order_items not yet reserved.
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
header('Cross-Origin-Resource-Policy: same-origin');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    // This API is intended to be served on the same origin as the frontend.
    http_response_code(204);
    exit;
}

try {
    require_once __DIR__ . '/bootstrap.php';
} catch (Throwable $error) {
    error_log('[Preorder bootstrap] ' . $error->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Сървърната конфигурация не може да бъде заредена. Свържи се с администратор.'], JSON_UNESCAPED_UNICODE);
    exit;
}

// Load APP_ENV from the private .env before deciding whether HSTS applies.
if (isHttpsRequest() && strtolower(trim((string)(getenv('APP_ENV') ?: 'production'))) === 'production') {
    header('Strict-Transport-Security: max-age=15552000');
}

require_once __DIR__ . '/lib/pos_adapter.php';
require_once __DIR__ . '/lib/fifo_allocator.php';
require_once __DIR__ . '/lib/order_mailer.php';

const APP_VERSION = '1.8.12';
$GLOBALS['APP_REQUEST_ID'] = bin2hex(random_bytes(16));
header('X-Request-ID: ' . $GLOBALS['APP_REQUEST_ID']);

final class ApiException extends RuntimeException
{
    public int $httpStatus;
    public array $extra;

    public function __construct(string $message, int $httpStatus = 400, array $extra = [])
    {
        parent::__construct($message);
        $this->httpStatus = $httpStatus;
        $this->extra = $extra;
    }
}

function jsonOut(array $data, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    dispatchQueuedNotificationsAfterResponse();
    exit;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dsn = sprintf(
        'pgsql:host=%s;port=%s;dbname=%s',
        getenv('DB_HOST') ?: '127.0.0.1',
        getenv('DB_PORT') ?: '5432',
        getenv('DB_NAME') ?: 'open_fest_shop'
    );

    $pdo = new PDO(
        $dsn,
        getenv('DB_USER') ?: 'postgres',
        getenv('DB_PASS') ?: '',
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );

    return $pdo;
}

function startAppSession(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $isHttps = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== '' && strtolower((string)$_SERVER['HTTPS']) !== 'off';
    $isProduction = strtolower(trim((string)(getenv('APP_ENV') ?: 'production'))) === 'production';
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    session_name('preorder_staff_session');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => ($isHttps || $isProduction),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();

    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
}

function pgBool(mixed $value): bool
{
    if (is_bool($value)) {
        return $value;
    }
    if (is_int($value) || is_float($value)) {
        return $value !== 0;
    }
    $normalized = strtolower(trim((string)$value));
    return in_array($normalized, ['1', 't', 'true', 'yes', 'y', 'on'], true);
}

function requestJson(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }

    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        throw new ApiException('Невалиден JSON формат на заявката.', 400);
    }
    return $decoded;
}

function requestMethod(): string
{
    return strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
}

function requestAction(): string
{
    return (string)($_GET['action'] ?? '');
}

function ensureSameOriginWhenProvided(): void
{
    $origin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
    if ($origin === '') {
        return;
    }

    $originParts = parse_url($origin);
    $serverHost = trim((string)($_SERVER['HTTP_HOST'] ?? ''));
    if (!is_array($originParts) || empty($originParts['scheme']) || empty($originParts['host']) || $serverHost === '') {
        throw new ApiException('Невалиден origin на заявката.', 403);
    }

    // Origin must be a bare origin (no credentials, path, query or fragment).
    if (isset($originParts['user']) || isset($originParts['pass']) || isset($originParts['path']) || isset($originParts['query']) || isset($originParts['fragment'])) {
        throw new ApiException('Невалиден origin на заявката.', 403);
    }

    $originScheme = strtolower((string)$originParts['scheme']);
    $serverScheme = isHttpsRequest() ? 'https' : 'http';
    if (!in_array($originScheme, ['http', 'https'], true) || $originScheme !== $serverScheme) {
        throw new ApiException('Заявката трябва да бъде изпратена от същия origin.', 403);
    }

    $originHost = strtolower((string)$originParts['host']);
    $serverName = strtolower($serverHost);
    $serverPort = null;

    // HTTP_HOST may include a port. Handle bracketed IPv6 literals as well.
    if (str_starts_with($serverName, '[')) {
        $closingBracket = strpos($serverName, ']');
        if ($closingBracket === false) throw new ApiException('Невалиден host на заявката.', 403);
        $serverPortPart = substr($serverName, $closingBracket + 1);
        $serverName = substr($serverName, 1, $closingBracket - 1);
        if ($serverPortPart !== '') {
            if (!preg_match('/^:(\d+)$/', $serverPortPart, $portMatch)) throw new ApiException('Невалиден port на заявката.', 403);
            $serverPort = (int)$portMatch[1];
        }
    } elseif (substr_count($serverName, ':') === 1) {
        [$serverName, $portPart] = explode(':', $serverName, 2);
        if ($portPart !== '') {
            if (!ctype_digit($portPart)) throw new ApiException('Невалиден port на заявката.', 403);
            $serverPort = (int)$portPart;
        }
    }

    $originPort = isset($originParts['port']) ? (int)$originParts['port'] : ($originScheme === 'https' ? 443 : 80);
    $effectiveServerPort = $serverPort ?? ($serverScheme === 'https' ? 443 : 80);
    if ($originHost !== $serverName || $originPort !== $effectiveServerPort) {
        throw new ApiException('Заявката трябва да бъде изпратена от същия origin.', 403);
    }
}

function requireCsrf(): void
{
    $provided = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    $expected = (string)($_SESSION['csrf_token'] ?? '');
    if ($provided === '' || $expected === '' || !hash_equals($expected, $provided)) {
        throw new ApiException('Сесията е невалидна или е изтекла. Обнови страницата и опитай отново.', 419);
    }
}

function isHttpsRequest(): bool
{
    return isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== '' && strtolower((string)$_SERVER['HTTPS']) !== 'off';
}

function requireHttpsForStaff(): void
{
    $environment = strtolower(trim((string)(getenv('APP_ENV') ?: 'production')));
    if ($environment === 'production' && !isHttpsRequest()) {
        throw new ApiException('Служебната част изисква HTTPS връзка.', 403);
    }
}

function appSecret(): string
{
    $secret = (string)(getenv('APP_SECRET') ?: '');
    if (strlen($secret) < 32 || str_starts_with($secret, 'REPLACE_')) {
        throw new ApiException('Липсва валиден APP_SECRET (минимум 32 байта). Свържи се с администратор.', 500);
    }
    return $secret;
}

function auditEvent(
    PDO $pdo,
    ?array $actor,
    string $actorType,
    string $eventKey,
    ?string $entityType,
    int|string|null $entityId,
    string $summary,
    array $details = [],
    ?string $actorUsernameOverride = null
): void {
    // Audit is deliberately best-effort at the HTTP boundary: a logging error
    // must never make a completed payment appear to have failed to the cashier.
    // Failure is written to the protected PHP error log with a request ID.
    try {
        $encoded = json_encode((object)$details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($encoded === false) $encoded = '{}';
        $stmt = $pdo->prepare(<<<'SQL'
            INSERT INTO audit_log (
                actor_staff_id, actor_username, actor_role, actor_type,
                event_key, entity_type, entity_id, summary, details, request_id
            ) VALUES (
                :actor_id, :actor_username, :actor_role, :actor_type,
                :event_key, :entity_type, :entity_id, :summary, CAST(:details AS jsonb), :request_id
            )
SQL
        );
        $stmt->execute([
            ':actor_id' => $actor['id'] ?? null,
            ':actor_username' => $actorUsernameOverride ?? ($actor['username'] ?? null),
            ':actor_role' => $actor['role'] ?? null,
            ':actor_type' => in_array($actorType, ['staff', 'public', 'anonymous', 'system'], true) ? $actorType : 'system',
            ':event_key' => substr($eventKey, 0, 80),
            ':entity_type' => $entityType !== null ? substr($entityType, 0, 40) : null,
            ':entity_id' => $entityId !== null ? substr((string)$entityId, 0, 80) : null,
            ':summary' => substr($summary, 0, 240),
            ':details' => $encoded,
            ':request_id' => (string)($GLOBALS['APP_REQUEST_ID'] ?? ''),
        ]);
    } catch (Throwable $error) {
        error_log('[Preorder audit ' . (string)($GLOBALS['APP_REQUEST_ID'] ?? 'unknown') . '] Write failed: ' . $error->getMessage());
    }
}

function loginThrottleKey(string $username): string
{
    $remoteAddress = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    // HMAC prevents storing raw IP addresses or a directly enumerable digest.
    return hash_hmac('sha256', strtolower(trim($username)) . "\n" . $remoteAddress, appSecret());
}

function assertLoginNotThrottled(PDO $pdo, string $keyHash): void
{
    $stmt = $pdo->prepare('SELECT blocked_until FROM staff_login_throttles WHERE key_hash = :key_hash');
    $stmt->execute([':key_hash' => $keyHash]);
    $blockedUntil = $stmt->fetchColumn();
    if ($blockedUntil !== false && $blockedUntil !== null) {
        $until = strtotime((string)$blockedUntil);
        if ($until !== false && $until > time()) {
            header('Retry-After: ' . max(1, $until - time()));
            throw new ApiException('Твърде много неуспешни опити. Опитай отново след известно време.', 429);
        }
    }
}

function recordFailedLogin(PDO $pdo, string $keyHash): int
{
    $limit = max(3, min(20, (int)(getenv('LOGIN_RATE_LIMIT_ATTEMPTS') ?: 8)));
    $window = max(60, min(3600, (int)(getenv('LOGIN_RATE_LIMIT_WINDOW_SECONDS') ?: 900)));
    $block = max(60, min(86400, (int)(getenv('LOGIN_RATE_LIMIT_BLOCK_SECONDS') ?: 900)));
    $pdo->beginTransaction();
    try {
        $insert = $pdo->prepare("INSERT INTO staff_login_throttles (key_hash) VALUES (:key_hash) ON CONFLICT (key_hash) DO NOTHING");
        $insert->execute([':key_hash' => $keyHash]);
        $select = $pdo->prepare('SELECT failure_count, window_started_at FROM staff_login_throttles WHERE key_hash = :key_hash FOR UPDATE');
        $select->execute([':key_hash' => $keyHash]);
        $row = $select->fetch();
        $windowStarted = strtotime((string)$row['window_started_at']);
        $expired = $windowStarted === false || $windowStarted < (time() - $window);
        $count = $expired ? 1 : ((int)$row['failure_count'] + 1);
        $update = $pdo->prepare(<<<'SQL'
            UPDATE staff_login_throttles
            SET failure_count = :count,
                window_started_at = CASE WHEN :expired THEN NOW() ELSE window_started_at END,
                blocked_until = CASE WHEN :blocked THEN NOW() + (CAST(:block_seconds AS INTEGER) * INTERVAL '1 second') ELSE NULL END,
                updated_at = NOW()
            WHERE key_hash = :key_hash
SQL
        );
        $update->execute([
            ':count' => $count,
            ':expired' => $expired ? 'true' : 'false',
            ':blocked' => $count >= $limit ? 'true' : 'false',
            ':block_seconds' => $block,
            ':key_hash' => $keyHash,
        ]);
        $pdo->commit();
        return $count;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function clearLoginFailures(PDO $pdo, string $keyHash): void
{
    $stmt = $pdo->prepare('DELETE FROM staff_login_throttles WHERE key_hash = :key_hash');
    $stmt->execute([':key_hash' => $keyHash]);
}

function clearStaffSession(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $params['path'],
            'domain' => $params['domain'],
            'secure' => $params['secure'],
            'httponly' => $params['httponly'],
            'samesite' => $params['samesite'] ?? 'Lax',
        ]);
    }
    if (session_status() === PHP_SESSION_ACTIVE) session_destroy();
    // Start a fresh anonymous session so the login screen receives a new CSRF token
    // without requiring a manual page reload after logout or session expiry.
    session_id('');
    session_start();
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function refreshStaffSession(): ?array
{
    $staff = (isset($_SESSION['staff']) && is_array($_SESSION['staff'])) ? $_SESSION['staff'] : null;
    if (!$staff) return null;
    $now = time();
    $idleLimit = max(300, min(86400, (int)(getenv('STAFF_SESSION_IDLE_SECONDS') ?: 1800)));
    $absoluteLimit = max($idleLimit, min(604800, (int)(getenv('STAFF_SESSION_ABSOLUTE_SECONDS') ?: 43200)));
    $lastActivity = (int)($_SESSION['staff_last_activity_at'] ?? 0);
    $authenticatedAt = (int)($_SESSION['staff_authenticated_at'] ?? 0);
    if ($lastActivity <= 0 || $authenticatedAt <= 0 || ($now - $lastActivity) > $idleLimit || ($now - $authenticatedAt) > $absoluteLimit) {
        clearStaffSession();
        return null;
    }
    $_SESSION['staff_last_activity_at'] = $now;
    return $staff;
}

function getStaffUsers(PDO $pdo): array
{
    $rows = $pdo->query("SELECT id, username, role, is_active, created_at, last_login_at FROM staff_users ORDER BY is_active DESC, role DESC, username ASC")->fetchAll();
    return ['users' => array_map(static fn(array $row): array => [
        'id' => (int)$row['id'],
        'username' => (string)$row['username'],
        'role' => (string)$row['role'],
        'is_active' => pgBool($row['is_active']),
        'created_at' => $row['created_at'],
        'last_login_at' => $row['last_login_at'],
    ], $rows)];
}

function createStaffUser(PDO $pdo, array $input): array
{
    $username = validateText($input['username'] ?? '', 'Потребителско име', 80, true);
    if (!preg_match('/^[\\pL\\pN._-]+$/u', $username)) throw new ApiException('Потребителското име може да съдържа букви, цифри, точка, тире и долна черта.', 422);
    $password = (string)($input['password'] ?? '');
    if (strlen($password) < 12 || strlen($password) > 4096) throw new ApiException('Паролата трябва да е минимум 12 символа.', 422);
    $role = (string)($input['role'] ?? 'cashier');
    if (!in_array($role, ['admin', 'cashier'], true)) throw new ApiException('Невалидна роля.', 422);
    $hash = password_hash($password, PASSWORD_DEFAULT);
    if ($hash === false) throw new ApiException('Паролата не може да бъде защитена.', 500);
    try {
        $stmt = $pdo->prepare("INSERT INTO staff_users (username, password_hash, role, is_active) VALUES (:username, :hash, :role, TRUE) RETURNING id, username, role, is_active, created_at, last_login_at");
        $stmt->execute([':username' => $username, ':hash' => $hash, ':role' => $role]);
        $row = $stmt->fetch();
        return ['id' => (int)$row['id'], 'username' => $row['username'], 'role' => $row['role'], 'is_active' => pgBool($row['is_active']), 'created_at' => $row['created_at'], 'last_login_at' => $row['last_login_at']];
    } catch (PDOException $error) {
        if ((string)$error->getCode() === '23505') throw new ApiException('Потребител с това име вече съществува.', 409);
        throw $error;
    }
}

function updateStaffUser(PDO $pdo, array $input, array $actor): array
{
    $userId = validateInteger($input['user_id'] ?? null, 'Служител', 1, PHP_INT_MAX);
    $role = (string)($input['role'] ?? '');
    $active = pgBool($input['is_active'] ?? false);
    $newPassword = (string)($input['password'] ?? '');
    if (!in_array($role, ['admin', 'cashier'], true)) throw new ApiException('Невалидна роля.', 422);
    if ($newPassword !== '' && (strlen($newPassword) < 12 || strlen($newPassword) > 4096)) throw new ApiException('Новата парола трябва да е минимум 12 символа.', 422);

    $pdo->beginTransaction();
    try {
        // Serialize staff role/activation changes to protect the last-admin invariant.
        $pdo->query('SELECT pg_advisory_xact_lock(741201, 3)')->fetchColumn();
        $stmt = $pdo->prepare('SELECT id, username, role, is_active, session_version FROM staff_users WHERE id = :id FOR UPDATE');
        $stmt->execute([':id' => $userId]);
        $target = $stmt->fetch();
        if (!$target) throw new ApiException('Служителят не е намерен.', 404);
        $wasActive = pgBool($target['is_active']);
        $wasAdmin = $target['role'] === 'admin' && $wasActive;
        if ($userId === (int)$actor['id'] && (!$active || $role !== 'admin')) throw new ApiException('Не можеш да деактивираш или понижиш собствения си администраторски профил.', 409);
        if ($wasAdmin && (!$active || $role !== 'admin')) {
            $count = (int)$pdo->query("SELECT COUNT(*) FROM staff_users WHERE is_active = TRUE AND role = 'admin'")->fetchColumn();
            if ($count <= 1) throw new ApiException('Не може да бъде деактивиран или понижен последният активен администратор.', 409);
        }
        if ($newPassword !== '') {
            $hash = password_hash($newPassword, PASSWORD_DEFAULT);
            $update = $pdo->prepare('UPDATE staff_users SET role = :role, is_active = :active, password_hash = :hash, session_version = session_version + 1, updated_at = NOW() WHERE id = :id');
            $update->execute([':role' => $role, ':active' => $active ? 'true' : 'false', ':hash' => $hash, ':id' => $userId]);
        } else {
            $update = $pdo->prepare('UPDATE staff_users SET role = :role, is_active = :active, session_version = session_version + 1, updated_at = NOW() WHERE id = :id');
            $update->execute([':role' => $role, ':active' => $active ? 'true' : 'false', ':id' => $userId]);
        }
        $pdo->commit();
        return ['id' => $userId, 'username' => (string)$target['username'], 'role' => $role, 'is_active' => $active, 'password_reset' => $newPassword !== ''];
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function currentStaff(): ?array
{
    if (empty($_SESSION['staff']) || !is_array($_SESSION['staff'])) {
        return null;
    }
    return $_SESSION['staff'];
}

function requireStaff(array $allowedRoles = ['admin', 'cashier']): array
{
    requireHttpsForStaff();
    $staff = refreshStaffSession();
    if (!$staff) {
        throw new ApiException('Сесията е изтекла. Влез отново в служебната част.', 401);
    }
    $freshStmt = db()->prepare('SELECT username, role, is_active, session_version FROM staff_users WHERE id = :id');
    $freshStmt->execute([':id' => (int)$staff['id']]);
    $fresh = $freshStmt->fetch();
    if (!$fresh || !pgBool($fresh['is_active']) || (int)$fresh['session_version'] !== (int)($staff['session_version'] ?? 0) || (string)$fresh['role'] !== (string)($staff['role'] ?? '')) {
        clearStaffSession();
        throw new ApiException('Служебният профил е променен или деактивиран. Влез отново.', 401);
    }
    if (!in_array((string)($staff['role'] ?? ''), $allowedRoles, true)) {
        throw new ApiException('Нямаш права за тази операция.', 403);
    }
    requireCsrf();
    return $staff;
}

function requirePublicPreorderOrigin(): void
{
    ensureSameOriginWhenProvided();
}

function textLength(string $text): int
{
    if (function_exists('mb_strlen')) {
        return mb_strlen($text, 'UTF-8');
    }
    $count = preg_match_all('/./us', $text, $matches);
    return $count === false ? strlen($text) : $count;
}

function validateText(mixed $value, string $field, int $maxLength, bool $required = false): string
{
    $text = trim((string)($value ?? ''));
    if ($required && $text === '') {
        throw new ApiException("Полето „{$field}“ е задължително.", 422);
    }
    if (textLength($text) > $maxLength) {
        throw new ApiException("Полето „{$field}“ е твърде дълго.", 422);
    }
    return $text;
}

function validatePrice(mixed $value): float
{
    if (!is_numeric($value)) {
        throw new ApiException('Невалидна цена.', 422);
    }
    $price = (float)$value;
    if (!is_finite($price) || $price < 0 || $price > 99999999.99) {
        throw new ApiException('Цената трябва да е валидно неотрицателно число.', 422);
    }
    return round($price, 2);
}

function validateInteger(mixed $value, string $field, int $min, int $max): int
{
    $parsed = filter_var($value, FILTER_VALIDATE_INT);
    if ($parsed === false || $parsed < $min || $parsed > $max) {
        throw new ApiException("Невалидна стойност за „{$field}“.", 422);
    }
    return (int)$parsed;
}

function createOrderNumber(PDO $pdo, string $channel): string
{
    $sequence = (int)$pdo->query("SELECT nextval('order_number_seq')")->fetchColumn();
    $prefix = $channel === 'desk' ? 'DSK-' : 'PRE-';
    $timezoneName = getenv('APP_TIMEZONE') ?: 'Europe/Sofia';
    try {
        $localDate = new DateTimeImmutable('now', new DateTimeZone($timezoneName));
    } catch (Throwable) {
        $localDate = new DateTimeImmutable('now', new DateTimeZone('Europe/Sofia'));
    }
    return $prefix . $localDate->format('ymd') . '-' . str_pad((string)$sequence, 8, '0', STR_PAD_LEFT);
}

function generatePickupCode(PDO $pdo): string
{
    $check = $pdo->prepare('SELECT 1 FROM orders WHERE UPPER(pickup_code) = :code');
    for ($attempt = 0; $attempt < 20; $attempt++) {
        $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $check->execute([':code' => $code]);
        if (!$check->fetchColumn()) return $code;
    }
    throw new ApiException('Не може да бъде генериран код за получаване. Опитай отново.', 500);
}

function lockInventory(PDO $pdo): void
{
    // One transaction-scoped advisory lock serializes inventory mutations.
    // FIFO allocation itself is independent per variant/SKU.
    $pdo->query('SELECT pg_advisory_xact_lock(741201, 2)')->fetchColumn();
}

function allocateFifoReservations(PDO $pdo): array
{
    // Fetch all pending, incomplete Pre-order lines. The planner allocates
    // independently per variant/SKU; one incomplete line cannot stop another.
    $lineStmt = $pdo->query("
        SELECT
            oi.id AS item_id,
            oi.order_id,
            o.order_number,
            oi.variant_id,
            oi.quantity,
            oi.reserved_quantity,
            v.on_hand_qty,
            v.reserved_qty
        FROM order_items oi
        JOIN orders o ON o.id = oi.order_id
        JOIN product_variants v ON v.id = oi.variant_id
        WHERE o.channel = 'preorder'
          AND o.status = 'pending'
          AND oi.reserved_quantity < oi.quantity
        ORDER BY oi.variant_id ASC, o.id ASC, oi.id ASC
        FOR UPDATE OF oi, v
    ");
    $plan = buildVariantFifoAllocationPlan($lineStmt->fetchAll());

    $updateVariant = $pdo->prepare("
        UPDATE product_variants
        SET reserved_qty = reserved_qty + :quantity, updated_at = NOW()
        WHERE id = :variant_id
        RETURNING id
    ");
    $updateItem = $pdo->prepare("
        UPDATE order_items
        SET reserved_quantity = reserved_quantity + :quantity_set
        WHERE id = :item_id
          AND reserved_quantity + :quantity_check <= quantity
        RETURNING id
    ");
    $insertMovement = $pdo->prepare("
        INSERT INTO stock_movements
            (variant_id, delta_qty, reserved_delta_qty, reason, reference_id, stock_model_version)
        VALUES (:variant_id, 0, :reserved_delta, 'preorder_reserved', :reference, 1)
    ");

    foreach ($plan['lines'] as $line) {
        $allocate = (int)$line['allocate_quantity'];
        if ($allocate <= 0) continue;
        $variantId = (int)$line['variant_id'];

        $updateVariant->execute([
            ':quantity' => $allocate,
            ':variant_id' => $variantId,
        ]);
        if (!$updateVariant->fetchColumn()) {
            throw new ApiException('Неуспешно актуализиране на резервираната наличност за вариант #' . $variantId . '.', 409);
        }

        $updateItem->execute([
            ':quantity_set' => $allocate,
            ':quantity_check' => $allocate,
            ':item_id' => (int)$line['item_id'],
        ]);
        if (!$updateItem->fetchColumn()) {
            throw new ApiException('Неуспешно актуализиране на резервираното количество за артикул #' . (int)$line['item_id'] . '.', 409);
        }

        $insertMovement->execute([
            ':variant_id' => $variantId,
            ':reserved_delta' => $allocate,
            ':reference' => (string)$line['order_number'],
        ]);
    }

    enqueueReadyNotifications($pdo);

    unset($plan['lines']);
    return $plan;
}

function getOrderReservationState(PDO $pdo, int $orderId): array
{
    $stmt = $pdo->prepare("
        SELECT
            COALESCE(SUM(quantity - reserved_quantity), 0)::INT AS backordered_quantity,
            COUNT(*) FILTER (WHERE reserved_quantity < quantity)::INT AS incomplete_lines,
            COUNT(*)::INT AS line_count
        FROM order_items
        WHERE order_id = :order_id
    ");
    $stmt->execute([':order_id' => $orderId]);
    $row = $stmt->fetch() ?: [];
    $backordered = (int)($row['backordered_quantity'] ?? 0);
    return [
        'ready_for_pickup' => (int)($row['line_count'] ?? 0) > 0 && (int)($row['incomplete_lines'] ?? 0) === 0,
        'backordered_quantity' => $backordered,
    ];
}


function runFifoAllocator(PDO $pdo): array
{
    $pdo->beginTransaction();
    try {
        lockInventory($pdo);
        $result = allocateFifoReservations($pdo);
        $pdo->commit();
        return $result;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function getPublicProducts(PDO $pdo, bool $includeInventoryDetails = false, bool $includeInactive = false): array
{
    $where = $includeInactive ? '' : 'WHERE p.is_active = TRUE AND (v.is_active = TRUE OR v.id IS NULL)';
    $rows = $pdo->query("
        SELECT
            p.id AS product_id, p.name, p.category, p.short_description, p.description,
            p.image_url, p.preorder_stock_policy, p.is_active AS product_is_active,
            p.is_featured, p.display_order AS product_display_order,
            v.id AS variant_id, v.sku, v.label, v.price_eur,
            v.on_hand_qty, v.reserved_qty, v.available_qty, v.allow_preorder,
            v.is_active AS variant_is_active, v.display_order AS variant_display_order,
            COALESCE((
                SELECT SUM(oi.quantity - oi.reserved_quantity)
                FROM order_items oi
                JOIN orders o ON o.id = oi.order_id
                WHERE oi.variant_id = v.id
                  AND o.channel = 'preorder'
                  AND o.status = 'pending'
            ), 0)::INT AS backordered_qty
        FROM products p
        LEFT JOIN product_variants v ON v.product_id = p.id
        {$where}
        ORDER BY p.is_featured DESC, p.display_order ASC, p.id DESC,
                 v.display_order ASC NULLS LAST, v.id ASC NULLS LAST
    ")->fetchAll();

    $products = [];
    foreach ($rows as $row) {
        $productId = (int)$row['product_id'];
        if (!isset($products[$productId])) {
            $products[$productId] = [
                'id' => $productId,
                'name' => $row['name'],
                'category' => $row['category'],
                'short_description' => $row['short_description'],
                'description' => $row['description'],
                'image_url' => $row['image_url'],
                'images' => [],
                'preorder_stock_policy' => $row['preorder_stock_policy'],
                'is_active' => pgBool($row['product_is_active']),
                'is_featured' => pgBool($row['is_featured']),
                'display_order' => (int)$row['product_display_order'],
                'variants' => [],
            ];
        }

        if ($row['variant_id'] === null) {
            continue;
        }
        $available = (int)$row['available_qty'];
        $variant = [
            'id' => (int)$row['variant_id'],
            'sku' => $row['sku'],
            'label' => $row['label'],
            'price_eur' => (float)$row['price_eur'],
            'available_qty' => $available,
            'stock_qty' => $available,
            'allow_preorder' => pgBool($row['allow_preorder']),
            'is_active' => pgBool($row['variant_is_active']),
            'display_order' => (int)$row['variant_display_order'],
        ];
        if ($includeInventoryDetails) {
            $variant['on_hand_qty'] = (int)$row['on_hand_qty'];
            $variant['reserved_qty'] = (int)$row['reserved_qty'];
            $variant['backordered_qty'] = (int)$row['backordered_qty'];
        }
        $products[$productId]['variants'][] = $variant;
    }

    if ($products !== []) {
        $ids = array_keys($products);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $imageStmt = $pdo->prepare("
            SELECT id, product_id, image_url, alt_text, sort_order, is_primary
            FROM product_images
            WHERE product_id IN ({$placeholders})
            ORDER BY product_id ASC, is_primary DESC, sort_order ASC, id ASC
        ");
        $imageStmt->execute($ids);
        foreach ($imageStmt->fetchAll() as $image) {
            $productId = (int)$image['product_id'];
            if (!isset($products[$productId])) continue;
            $products[$productId]['images'][] = [
                'id' => (int)$image['id'],
                'image_url' => (string)$image['image_url'],
                'alt_text' => (string)($image['alt_text'] ?? ''),
                'sort_order' => (int)$image['sort_order'],
                'is_primary' => pgBool($image['is_primary']),
            ];
        }
        foreach ($products as &$product) {
            if ($product['images'] !== []) {
                $primary = null;
                foreach ($product['images'] as $image) {
                    if ($image['is_primary']) { $primary = $image; break; }
                }
                $product['image_url'] = $primary['image_url'] ?? $product['images'][0]['image_url'];
            } elseif (!empty($product['image_url'])) {
                $product['images'][] = [
                    'id' => null,
                    'image_url' => (string)$product['image_url'],
                    'alt_text' => (string)$product['name'],
                    'sort_order' => 0,
                    'is_primary' => true,
                ];
            }
        }
        unset($product);
    }

    return array_values($products);
}

function getStaffBootstrap(PDO $pdo): array
{
    $products = getPublicProducts($pdo, true);

    $ordersRows = $pdo->query("
        SELECT id, order_number, channel, status, customer_name, customer_contact,
               payment_method, pos_tx_ref, total_eur, created_at
        FROM orders
        ORDER BY id DESC
        LIMIT 100
    ")->fetchAll();

    $orders = [];
    $orderIds = [];
    foreach ($ordersRows as $order) {
        $id = (int)$order['id'];
        $orderIds[] = $id;
        $orders[$id] = [
            'id' => $id,
            'order_number' => $order['order_number'],
            'channel' => $order['channel'],
            'status' => $order['status'],
            'customer_name' => $order['customer_name'],
            'customer_contact' => $order['customer_contact'],
            'payment_method' => $order['payment_method'],
            'pos_tx_ref' => $order['pos_tx_ref'],
            'total_eur' => (float)$order['total_eur'],
            'created_at' => $order['created_at'],
            'ready_for_pickup' => $order['status'] !== 'pending',
            'backordered_quantity' => 0,
            'latest_payment' => null,
            'items' => [],
        ];
    }

    if ($orderIds !== []) {
        $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
        $itemStmt = $pdo->prepare("
            SELECT
                oi.id, oi.order_id, oi.variant_id, oi.quantity, oi.reserved_quantity,
                oi.unit_price_eur, (oi.quantity - oi.reserved_quantity) AS backordered_quantity,
                COALESCE(oi.sku_snapshot, v.sku) AS sku,
                COALESCE(oi.variant_label_snapshot, v.label) AS variant_label,
                COALESCE(oi.product_name_snapshot, p.name) AS product_name
            FROM order_items oi
            JOIN product_variants v ON v.id = oi.variant_id
            JOIN products p ON p.id = v.product_id
            WHERE oi.order_id IN ({$placeholders})
            ORDER BY oi.id ASC
        ");
        $itemStmt->execute($orderIds);
        foreach ($itemStmt->fetchAll() as $item) {
            $orderId = (int)$item['order_id'];
            if (isset($orders[$orderId])) {
                $orders[$orderId]['items'][] = [
                    'id' => (int)$item['id'],
                    'variant_id' => (int)$item['variant_id'],
                    'product_name' => $item['product_name'],
                    'variant_label' => $item['variant_label'],
                    'sku' => $item['sku'],
                    'quantity' => (int)$item['quantity'],
                    'reserved_quantity' => (int)$item['reserved_quantity'],
                    'backordered_quantity' => (int)$item['backordered_quantity'],
                    'unit_price_eur' => (float)$item['unit_price_eur'],
                ];
                $orders[$orderId]['backordered_quantity'] += (int)$item['backordered_quantity'];
            }
        }

        foreach ($orders as $id => $order) {
            if ($order['status'] === 'pending' && $order['channel'] === 'preorder') {
                $orders[$id]['ready_for_pickup'] = $order['items'] !== [] && $order['backordered_quantity'] === 0;
            } elseif ($order['status'] === 'pending') {
                $orders[$id]['ready_for_pickup'] = false;
            }
        }
    }

    // Latest payment attempt per visible order (including legacy imported payments).
    if ($orderIds !== []) {
        $latestPaymentSql = "
            SELECT DISTINCT ON (p.order_id)
                p.order_id, p.id, p.payment_method, p.provider, p.status,
                p.transaction_ref, p.error_code, p.error_message,
                p.fiscal_print_result, p.receipt_number, p.invoice_number,
                p.z_number, p.receipt_date, p.fiscal_warning
            FROM payments p
            WHERE p.order_id IN ($placeholders)
            ORDER BY p.order_id, p.id DESC
        ";
        $latestPaymentStmt = $pdo->prepare($latestPaymentSql);
        $latestPaymentStmt->execute($orderIds);
        foreach ($latestPaymentStmt->fetchAll() as $paymentRow) {
            $orderId = (int)$paymentRow['order_id'];
            if (isset($orders[$orderId])) {
                $orders[$orderId]['latest_payment'] = [
                    'id' => (int)$paymentRow['id'],
                    'payment_method' => $paymentRow['payment_method'],
                    'provider' => $paymentRow['provider'],
                    'status' => $paymentRow['status'],
                    'transaction_ref' => $paymentRow['transaction_ref'],
                    'error_code' => $paymentRow['error_code'],
                    'error_message' => $paymentRow['error_message'],
                    'fiscal_print_result' => $paymentRow['fiscal_print_result'],
                    'receipt_number' => $paymentRow['receipt_number'] !== null ? (int)$paymentRow['receipt_number'] : null,
                    'invoice_number' => $paymentRow['invoice_number'] !== null ? (int)$paymentRow['invoice_number'] : null,
                    'z_number' => $paymentRow['z_number'] !== null ? (int)$paymentRow['z_number'] : null,
                    'receipt_date' => $paymentRow['receipt_date'],
                    'fiscal_warning' => $paymentRow['fiscal_warning'],
                ];
            }
        }
    }

    $paymentsRows = $pdo->query("
        SELECT p.id, p.order_id, o.order_number, o.channel AS order_channel,
               p.payment_method, p.provider, p.status, p.amount_eur, p.currency,
               p.transaction_ref, p.provider_payment_id, p.error_code, p.error_message,
               p.fiscal_print_result, p.receipt_number, p.invoice_number, p.z_number,
               p.receipt_date, p.fiscal_warning,
               p.resolution_note, p.created_at, p.updated_at, p.completed_at,
               p.created_by, creator.username AS created_by_username,
               p.resolved_by, resolver.username AS resolved_by_username
        FROM payments p
        JOIN orders o ON o.id = p.order_id
        LEFT JOIN staff_users creator ON creator.id = p.created_by
        LEFT JOIN staff_users resolver ON resolver.id = p.resolved_by
        ORDER BY p.id DESC
        LIMIT 200
    ")->fetchAll();
    $payments = array_map(static function (array $p): array {
        return [
            'id' => (int)$p['id'],
            'order_id' => (int)$p['order_id'],
            'order_number' => $p['order_number'],
            'order_channel' => $p['order_channel'],
            'payment_method' => $p['payment_method'],
            'provider' => $p['provider'],
            'status' => $p['status'],
            'amount_eur' => (float)$p['amount_eur'],
            'currency' => trim((string)$p['currency']),
            'transaction_ref' => $p['transaction_ref'],
            'provider_payment_id' => $p['provider_payment_id'],
            'error_code' => $p['error_code'],
            'error_message' => $p['error_message'],
            'fiscal_print_result' => $p['fiscal_print_result'],
            'receipt_number' => $p['receipt_number'] !== null ? (int)$p['receipt_number'] : null,
            'invoice_number' => $p['invoice_number'] !== null ? (int)$p['invoice_number'] : null,
            'z_number' => $p['z_number'] !== null ? (int)$p['z_number'] : null,
            'receipt_date' => $p['receipt_date'],
            'fiscal_warning' => $p['fiscal_warning'],
            'resolution_note' => $p['resolution_note'],
            'created_at' => $p['created_at'],
            'updated_at' => $p['updated_at'],
            'completed_at' => $p['completed_at'],
            'created_by_username' => $p['created_by_username'],
            'resolved_by_username' => $p['resolved_by_username'],
        ];
    }, $paymentsRows);

    $movementRows = $pdo->query("
        SELECT sm.id, sm.variant_id, sm.delta_qty, sm.reserved_delta_qty,
               sm.stock_model_version, sm.reason, sm.reference_id, sm.created_at,
               v.sku, v.label AS variant_label, p.name AS product_name
        FROM stock_movements sm
        JOIN product_variants v ON v.id = sm.variant_id
        JOIN products p ON p.id = v.product_id
        ORDER BY sm.id DESC
        LIMIT 150
    ")->fetchAll();

    $movements = array_map(static function (array $movement): array {
        return [
            'id' => (int)$movement['id'],
            'variant_id' => (int)$movement['variant_id'],
            'product_name' => $movement['product_name'],
            'variant_label' => $movement['variant_label'],
            'sku' => $movement['sku'],
            'delta_qty' => (int)$movement['delta_qty'],
            'reserved_delta_qty' => (int)$movement['reserved_delta_qty'],
            'stock_model_version' => (int)$movement['stock_model_version'],
            'reason' => $movement['reason'],
            'reference_id' => $movement['reference_id'],
            'created_at' => $movement['created_at'],
        ];
    }, $movementRows);

    $summaryRow = $pdo->query("
        SELECT
            COALESCE(SUM(total_eur) FILTER (WHERE status = 'paid'), 0) AS paid_total_eur,
            COALESCE(SUM(total_eur) FILTER (WHERE status = 'paid' AND payment_method = 'cash'), 0) AS cash_paid_eur,
            COALESCE(SUM(total_eur) FILTER (WHERE status = 'paid' AND payment_method = 'pos_terminal'), 0) AS pos_paid_eur,
            COALESCE(SUM(total_eur) FILTER (WHERE status = 'paid' AND channel = 'desk'), 0) AS desk_paid_eur,
            COALESCE(SUM(total_eur) FILTER (WHERE status = 'paid' AND channel = 'preorder'), 0) AS preorder_paid_eur,
            COALESCE(SUM(total_eur) FILTER (WHERE status = 'pending'), 0) AS pending_total_eur,
            COUNT(*) FILTER (WHERE status = 'paid') AS paid_count,
            COUNT(*) FILTER (WHERE status = 'pending') AS pending_count,
            COUNT(*) FILTER (WHERE status = 'cancelled') AS cancelled_count,
            COUNT(*) AS total_orders,
            COUNT(*) FILTER (
                WHERE status = 'pending' AND channel = 'preorder'
                  AND NOT EXISTS (
                      SELECT 1 FROM order_items oi
                      WHERE oi.order_id = orders.id AND oi.reserved_quantity < oi.quantity
                  )
            ) AS ready_pending_count,
            COUNT(*) FILTER (
                WHERE status = 'pending' AND channel = 'preorder'
                  AND EXISTS (
                      SELECT 1 FROM order_items oi
                      WHERE oi.order_id = orders.id AND oi.reserved_quantity < oi.quantity
                  )
            ) AS backorder_pending_count
        FROM orders
    ")->fetch() ?: [];

    $paid = (float)$summaryRow['paid_total_eur'];
    $pending = (float)$summaryRow['pending_total_eur'];
    $settings = $pdo->query('SELECT preorder_active FROM store_settings WHERE id = 1')->fetch();

    return [
        'version' => APP_VERSION,
        'preorder_active' => pgBool($settings['preorder_active'] ?? false),
        'products' => $products,
        'orders' => array_values($orders),
        'orders_returned' => count($orders),
        'orders_list_limit' => 100,
        'payments' => $payments,
        'payments_list_limit' => 200,
        'movements' => $movements,
        'movements_returned' => count($movements),
        'movements_list_limit' => 150,
        'summary' => [
            'paidTotalEur' => $paid,
            'cashPaidEur' => (float)$summaryRow['cash_paid_eur'],
            'posPaidEur' => (float)$summaryRow['pos_paid_eur'],
            'deskPaidEur' => (float)$summaryRow['desk_paid_eur'],
            'preorderPaidEur' => (float)$summaryRow['preorder_paid_eur'],
            'activeTotalEur' => $paid + $pending,
            'pendingTotalEur' => $pending,
            'paidCount' => (int)$summaryRow['paid_count'],
            'pendingCount' => (int)$summaryRow['pending_count'],
            'readyPendingCount' => (int)$summaryRow['ready_pending_count'],
            'backorderPendingCount' => (int)$summaryRow['backorder_pending_count'],
            'cancelledCount' => (int)$summaryRow['cancelled_count'],
            'totalOrders' => (int)$summaryRow['total_orders'],
        ],
    ];
}

function validateStockPolicy(mixed $value): string
{
    $policy = (string)($value ?? 'stock_only');
    if (!in_array($policy, ['stock_only', 'backorder'], true)) {
        throw new ApiException('Невалидна политика за Pre-order.', 422);
    }
    return $policy;
}

function createProduct(PDO $pdo, array $input): array
{
    $name = validateText($input['name'] ?? '', 'Име на продукт', 160, true);
    $description = validateText($input['description'] ?? '', 'Описание', 10000);
    $shortDescription = validateText($input['short_description'] ?? '', 'Кратко описание', 300);
    $category = validateText($input['category'] ?? '', 'Категория', 80);
    $imageUrl = validateText($input['image_url'] ?? '', 'URL на снимка', 2048);
    if ($imageUrl !== '' && (!filter_var($imageUrl, FILTER_VALIDATE_URL) || !in_array(strtolower((string)parse_url($imageUrl, PHP_URL_SCHEME)), ['http', 'https'], true))) {
        throw new ApiException('URL адресът на снимката трябва да е валиден HTTP/HTTPS адрес.', 422);
    }

    $sku = strtoupper(validateText($input['sku'] ?? '', 'SKU', 64, true));
    $label = validateText($input['label'] ?? '', 'Вариант', 120, true);
    $price = validatePrice($input['price_eur'] ?? null);
    $stock = validateInteger($input['stock_qty'] ?? 0, 'Начална физическа наличност', 0, 100000000);
    $allowPreorder = pgBool($input['allow_preorder'] ?? true);
    $stockPolicy = validateStockPolicy($input['preorder_stock_policy'] ?? 'stock_only');

    $pdo->beginTransaction();
    try {
        lockInventory($pdo);
        $insertProduct = $pdo->prepare("
            INSERT INTO products (name, category, short_description, description, image_url, preorder_stock_policy, is_active, is_featured, updated_at)
            VALUES (:name, :category, :short_description, :description, :image_url, :policy, TRUE, FALSE, NOW())
            RETURNING id
        ");
        $insertProduct->execute([
            ':name' => $name,
            ':category' => $category !== '' ? $category : null,
            ':short_description' => $shortDescription !== '' ? $shortDescription : null,
            ':description' => $description !== '' ? $description : null,
            ':image_url' => $imageUrl !== '' ? $imageUrl : null,
            ':policy' => $stockPolicy,
        ]);
        $productId = (int)$insertProduct->fetchColumn();
        if ($imageUrl !== '') {
            $imageInsert = $pdo->prepare("INSERT INTO product_images (product_id, image_url, alt_text, sort_order, is_primary) VALUES (:product_id, :image_url, :alt_text, 0, TRUE)");
            $imageInsert->execute([':product_id' => $productId, ':image_url' => $imageUrl, ':alt_text' => $name]);
        }

        $insertVariant = $pdo->prepare("
            INSERT INTO product_variants (product_id, sku, label, price_eur, on_hand_qty, reserved_qty, allow_preorder)
            VALUES (:product_id, :sku, :label, :price, :on_hand, 0, :allow_preorder)
            RETURNING id
        ");
        $insertVariant->execute([
            ':product_id' => $productId,
            ':sku' => $sku,
            ':label' => $label,
            ':price' => number_format($price, 2, '.', ''),
            ':on_hand' => $stock,
            ':allow_preorder' => $allowPreorder ? 'true' : 'false',
        ]);
        $variantId = (int)$insertVariant->fetchColumn();

        if ($stock !== 0) {
            $movement = $pdo->prepare("
                INSERT INTO stock_movements (variant_id, delta_qty, reserved_delta_qty, reason, reference_id, stock_model_version)
                VALUES (:variant_id, :delta, 0, 'initial_stock', :reference, 1)
            ");
            $movement->execute([
                ':variant_id' => $variantId,
                ':delta' => $stock,
                ':reference' => 'PROD-' . $productId,
            ]);
        }

        $pdo->commit();
        return [
            'product_id' => $productId,
            'variant_id' => $variantId,
            'name' => $name,
            'sku' => $sku,
            'preorder_stock_policy' => $stockPolicy,
            'on_hand_qty' => $stock,
            'available_qty' => $stock,
        ];
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function validateProductImageUrl(mixed $value): string
{
    $url = validateText($value ?? '', 'URL на снимка', 2048);
    if ($url === '') return '';
    $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
    if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array($scheme, ['http', 'https'], true)) {
        throw new ApiException('URL адресът на снимката трябва да е валиден HTTP/HTTPS адрес.', 422);
    }
    return $url;
}

function updateProduct(PDO $pdo, array $input): array
{
    $productId = validateInteger($input['product_id'] ?? null, 'Продукт', 1, PHP_INT_MAX);
    $name = validateText($input['name'] ?? '', 'Име на продукт', 160, true);
    $category = validateText($input['category'] ?? '', 'Категория', 80);
    $shortDescription = validateText($input['short_description'] ?? '', 'Кратко описание', 300);
    $description = validateText($input['description'] ?? '', 'Описание', 10000);
    $policy = validateStockPolicy($input['preorder_stock_policy'] ?? 'stock_only');
    $active = pgBool($input['is_active'] ?? false);
    $featured = pgBool($input['is_featured'] ?? false);
    $displayOrder = validateInteger($input['display_order'] ?? 0, 'Ред на показване', 0, 1000000);

    $pdo->beginTransaction();
    try {
        lockInventory($pdo);
        $check = $pdo->prepare('SELECT id, preorder_stock_policy FROM products WHERE id = :id FOR UPDATE');
        $check->execute([':id' => $productId]);
        $existing = $check->fetch();
        if (!$existing) throw new ApiException('Продуктът не съществува.', 404);

        if ($policy === 'stock_only' && $existing['preorder_stock_policy'] !== 'stock_only') {
            $pending = $pdo->prepare("
                SELECT COUNT(*) FROM order_items oi
                JOIN orders o ON o.id = oi.order_id
                JOIN product_variants v ON v.id = oi.variant_id
                WHERE v.product_id = :product_id AND o.channel = 'preorder'
                  AND o.status = 'pending' AND oi.reserved_quantity < oi.quantity
            ");
            $pending->execute([':product_id' => $productId]);
            if ((int)$pending->fetchColumn() > 0) {
                throw new ApiException('Не може да се изключи Backorder, докато има чакащи неосигурени количества.', 409);
            }
        }

        $update = $pdo->prepare("
            UPDATE products
            SET name = :name, category = :category, short_description = :short_description,
                description = :description, preorder_stock_policy = :policy,
                is_active = :is_active, is_featured = :is_featured,
                display_order = :display_order, updated_at = NOW()
            WHERE id = :id
        ");
        $update->execute([
            ':name' => $name,
            ':category' => $category !== '' ? $category : null,
            ':short_description' => $shortDescription !== '' ? $shortDescription : null,
            ':description' => $description !== '' ? $description : null,
            ':policy' => $policy,
            ':is_active' => $active ? 'true' : 'false',
            ':is_featured' => $featured ? 'true' : 'false',
            ':display_order' => $displayOrder,
            ':id' => $productId,
        ]);
        $pdo->commit();
        return ['product_id' => $productId, 'name' => $name, 'is_active' => $active, 'is_featured' => $featured, 'preorder_stock_policy' => $policy];
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function updateVariant(PDO $pdo, array $input): array
{
    $variantId = validateInteger($input['variant_id'] ?? null, 'Вариант', 1, PHP_INT_MAX);
    $sku = strtoupper(validateText($input['sku'] ?? '', 'SKU', 64, true));
    $label = validateText($input['label'] ?? '', 'Вариант', 120, true);
    $price = validatePrice($input['price_eur'] ?? null);
    $allowPreorder = pgBool($input['allow_preorder'] ?? false);
    $active = pgBool($input['is_active'] ?? false);
    $displayOrder = validateInteger($input['display_order'] ?? 0, 'Ред на показване', 0, 1000000);

    $pdo->beginTransaction();
    try {
        lockInventory($pdo);
        $check = $pdo->prepare('SELECT id, product_id FROM product_variants WHERE id = :id FOR UPDATE');
        $check->execute([':id' => $variantId]);
        $row = $check->fetch();
        if (!$row) throw new ApiException('Вариантът не съществува.', 404);

        $update = $pdo->prepare("
            UPDATE product_variants
            SET sku = :sku, label = :label, price_eur = :price,
                allow_preorder = :allow_preorder, is_active = :is_active,
                display_order = :display_order, updated_at = NOW()
            WHERE id = :id
        ");
        $update->execute([
            ':sku' => $sku,
            ':label' => $label,
            ':price' => number_format($price, 2, '.', ''),
            ':allow_preorder' => $allowPreorder ? 'true' : 'false',
            ':is_active' => $active ? 'true' : 'false',
            ':display_order' => $displayOrder,
            ':id' => $variantId,
        ]);
        $pdo->commit();
        return ['variant_id' => $variantId, 'product_id' => (int)$row['product_id'], 'sku' => $sku, 'label' => $label, 'price_eur' => $price, 'allow_preorder' => $allowPreorder, 'is_active' => $active];
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function createProductImageRecord(PDO $pdo, int $productId, string $imageUrl, string $altText = ''): array
{
    $pdo->beginTransaction();
    try {
        $productStmt = $pdo->prepare('SELECT id, name FROM products WHERE id = :id FOR UPDATE');
        $productStmt->execute([':id' => $productId]);
        $product = $productStmt->fetch();
        if (!$product) throw new ApiException('Продуктът не съществува.', 404);

        $countStmt = $pdo->prepare('SELECT COUNT(*) FROM product_images WHERE product_id = :product_id');
        $countStmt->execute([':product_id' => $productId]);
        $count = (int)$countStmt->fetchColumn();
        if ($count >= 12) throw new ApiException('Един продукт може да има максимум 12 снимки.', 409);
        $isPrimary = $count === 0;
        $insert = $pdo->prepare('INSERT INTO product_images (product_id, image_url, alt_text, sort_order, is_primary) VALUES (:product_id, :image_url, :alt_text, :sort_order, :is_primary) RETURNING id');
        $insert->execute([
            ':product_id' => $productId,
            ':image_url' => $imageUrl,
            ':alt_text' => $altText !== '' ? $altText : (string)$product['name'],
            ':sort_order' => $count,
            ':is_primary' => $isPrimary ? 'true' : 'false',
        ]);
        $imageId = (int)$insert->fetchColumn();
        if ($isPrimary) {
            $update = $pdo->prepare('UPDATE products SET image_url = :image_url, updated_at = NOW() WHERE id = :id');
            $update->execute([':image_url' => $imageUrl, ':id' => $productId]);
        }
        $pdo->commit();
        return ['id' => $imageId, 'product_id' => $productId, 'image_url' => $imageUrl, 'alt_text' => $altText !== '' ? $altText : (string)$product['name'], 'sort_order' => $count, 'is_primary' => $isPrimary];
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function addProductImageUrl(PDO $pdo, array $input): array
{
    $productId = validateInteger($input['product_id'] ?? null, 'Продукт', 1, PHP_INT_MAX);
    $url = validateProductImageUrl($input['image_url'] ?? '');
    if ($url === '') throw new ApiException('Въведи URL на снимката.', 422);
    $alt = validateText($input['alt_text'] ?? '', 'Алтернативен текст', 200);
    return createProductImageRecord($pdo, $productId, $url, $alt);
}

function uploadProductImage(PDO $pdo, int $productId, array $file, string $altText = ''): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new ApiException('Качването на снимката не беше успешно (код ' . (int)($file['error'] ?? -1) . ').', 422);
    }
    $tmp = (string)($file['tmp_name'] ?? '');
    $size = (int)($file['size'] ?? 0);
    if ($size <= 0 || $size > 5 * 1024 * 1024 || !is_uploaded_file($tmp)) {
        throw new ApiException('Снимката трябва да е до 5 MB и да е валиден качен файл.', 422);
    }
    $imageInfo = @getimagesize($tmp);
    if (!is_array($imageInfo)) throw new ApiException('Файлът не е валидно изображение.', 422);
    $mime = (string)($imageInfo['mime'] ?? '');
    $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!isset($extensions[$mime])) throw new ApiException('Позволени формати: JPEG, PNG и WebP. SVG и други файлове не се приемат.', 422);
    if ((int)($imageInfo[0] ?? 0) > 8000 || (int)($imageInfo[1] ?? 0) > 8000) {
        throw new ApiException('Размерите на изображението не могат да надвишават 8000 × 8000 px.', 422);
    }

    $projectRoot = dirname(__DIR__);
    $uploadDir = $projectRoot . '/uploads/products';
    if (!is_dir($uploadDir) && !@mkdir($uploadDir, 0750, true) && !is_dir($uploadDir)) {
        throw new ApiException('Директорията за продуктови снимки не може да бъде създадена. Провери правата за запис.', 500);
    }
    if (!is_writable($uploadDir)) throw new ApiException('Директорията за продуктови снимки няма права за запис.', 500);

    $filename = bin2hex(random_bytes(20)) . '.' . $extensions[$mime];
    $destination = $uploadDir . '/' . $filename;
    if (!move_uploaded_file($tmp, $destination)) throw new ApiException('Снимката не може да бъде записана на сървъра.', 500);
    @chmod($destination, 0640);

    $scriptPath = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? '/backend/api.php'));
    $basePath = rtrim(dirname(dirname($scriptPath)), '/.');
    $url = ($basePath === '' ? '' : $basePath) . '/uploads/products/' . $filename;
    try {
        return createProductImageRecord($pdo, $productId, $url, $altText);
    } catch (Throwable $error) {
        @unlink($destination);
        throw $error;
    }
}

function setPrimaryProductImage(PDO $pdo, array $input): array
{
    $productId = validateInteger($input['product_id'] ?? null, 'Продукт', 1, PHP_INT_MAX);
    $imageId = validateInteger($input['image_id'] ?? null, 'Снимка', 1, PHP_INT_MAX);
    $pdo->beginTransaction();
    try {
        $productLock = $pdo->prepare('SELECT id FROM products WHERE id = :product_id FOR UPDATE');
        $productLock->execute([':product_id' => $productId]);
        if (!$productLock->fetch()) throw new ApiException('Продуктът не съществува.', 404);
        $imageStmt = $pdo->prepare('SELECT id, image_url FROM product_images WHERE id = :image_id AND product_id = :product_id FOR UPDATE');
        $imageStmt->execute([':image_id' => $imageId, ':product_id' => $productId]);
        $image = $imageStmt->fetch();
        if (!$image) throw new ApiException('Снимката не принадлежи на този продукт.', 404);
        $pdo->prepare('UPDATE product_images SET is_primary = FALSE WHERE product_id = :product_id')->execute([':product_id' => $productId]);
        $pdo->prepare('UPDATE product_images SET is_primary = TRUE WHERE id = :image_id')->execute([':image_id' => $imageId]);
        $pdo->prepare('UPDATE products SET image_url = :image_url, updated_at = NOW() WHERE id = :product_id')->execute([':image_url' => $image['image_url'], ':product_id' => $productId]);
        $pdo->commit();
        return ['product_id' => $productId, 'image_id' => $imageId, 'image_url' => $image['image_url']];
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function deleteProductImage(PDO $pdo, array $input): array
{
    $productId = validateInteger($input['product_id'] ?? null, 'Продукт', 1, PHP_INT_MAX);
    $imageId = validateInteger($input['image_id'] ?? null, 'Снимка', 1, PHP_INT_MAX);
    $fileToDelete = null;
    $primaryImageUrl = null;
    $pdo->beginTransaction();
    try {
        // Serialize gallery mutations for this product and preserve the current
        // primary image when a non-primary image is deleted.
        $productLock = $pdo->prepare('SELECT id FROM products WHERE id = :product_id FOR UPDATE');
        $productLock->execute([':product_id' => $productId]);
        if (!$productLock->fetch()) throw new ApiException('Продуктът не съществува.', 404);

        $stmt = $pdo->prepare('SELECT id, image_url, is_primary FROM product_images WHERE id = :image_id AND product_id = :product_id FOR UPDATE');
        $stmt->execute([':image_id' => $imageId, ':product_id' => $productId]);
        $image = $stmt->fetch();
        if (!$image) throw new ApiException('Снимката не е намерена.', 404);
        $wasPrimary = pgBool($image['is_primary']);

        $pdo->prepare('DELETE FROM product_images WHERE id = :id')->execute([':id' => $imageId]);

        if ($wasPrimary) {
            $nextStmt = $pdo->prepare('SELECT id, image_url FROM product_images WHERE product_id = :product_id ORDER BY sort_order, id LIMIT 1 FOR UPDATE');
            $nextStmt->execute([':product_id' => $productId]);
            $next = $nextStmt->fetch();
            if ($next) {
                $pdo->prepare('UPDATE product_images SET is_primary = FALSE WHERE product_id = :product_id')->execute([':product_id' => $productId]);
                $pdo->prepare('UPDATE product_images SET is_primary = TRUE WHERE id = :id')->execute([':id' => (int)$next['id']]);
                $primaryImageUrl = (string)$next['image_url'];
                $pdo->prepare('UPDATE products SET image_url = :url, updated_at = NOW() WHERE id = :product_id')->execute([':url' => $primaryImageUrl, ':product_id' => $productId]);
            } else {
                $pdo->prepare('UPDATE products SET image_url = NULL, updated_at = NOW() WHERE id = :product_id')->execute([':product_id' => $productId]);
            }
        } else {
            $primaryStmt = $pdo->prepare('SELECT image_url FROM product_images WHERE product_id = :product_id AND is_primary = TRUE LIMIT 1');
            $primaryStmt->execute([':product_id' => $productId]);
            $value = $primaryStmt->fetchColumn();
            $primaryImageUrl = $value !== false ? (string)$value : null;
        }

        // Do not remove an uploaded file if another product/gallery entry still
        // references the same URL.
        $referenceStmt = $pdo->prepare('SELECT COUNT(*) FROM product_images WHERE image_url = :image_url');
        $referenceStmt->execute([':image_url' => (string)$image['image_url']]);
        $stillReferenced = (int)$referenceStmt->fetchColumn() > 0;
        $pdo->commit();

        if (!$stillReferenced) {
            $prefix = '/uploads/products/';
            $urlParts = parse_url((string)$image['image_url']);
            $urlPath = (string)($urlParts['path'] ?? '');
            // Uploaded images are stored as same-site relative URLs. Never
            // unlink a local file for an externally-hosted gallery URL.
            $isLocalUrl = !isset($urlParts['host']);
            if ($isLocalUrl && str_contains($urlPath, $prefix)) {
                $basename = basename($urlPath);
                if ($basename !== '' && preg_match('/^[a-f0-9]{40}\.(jpg|png|webp)$/', $basename)) {
                    $candidate = dirname(__DIR__) . '/uploads/products/' . $basename;
                    $realDir = realpath(dirname(__DIR__) . '/uploads/products');
                    $realFile = realpath($candidate);
                    if ($realDir && $realFile && str_starts_with($realFile, $realDir . DIRECTORY_SEPARATOR)) {
                        $fileToDelete = $realFile;
                    }
                }
            }
        }
        if ($fileToDelete) @unlink($fileToDelete);

        return [
            'product_id' => $productId,
            'image_id' => $imageId,
            'was_primary' => $wasPrimary,
            'primary_image_url' => $primaryImageUrl,
        ];
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function addVariant(PDO $pdo, array $input): array
{
    $productId = validateInteger($input['product_id'] ?? null, 'Продукт', 1, PHP_INT_MAX);
    $sku = strtoupper(validateText($input['sku'] ?? '', 'SKU', 64, true));
    $label = validateText($input['label'] ?? '', 'Вариант', 120, true);
    $price = validatePrice($input['price_eur'] ?? null);
    $stock = validateInteger($input['stock_qty'] ?? 0, 'Начална физическа наличност', 0, 100000000);
    $allowPreorder = pgBool($input['allow_preorder'] ?? true);

    $pdo->beginTransaction();
    try {
        lockInventory($pdo);
        $check = $pdo->prepare('SELECT id FROM products WHERE id = :id AND is_active = TRUE FOR UPDATE');
        $check->execute([':id' => $productId]);
        if (!$check->fetch()) {
            throw new ApiException('Избраният продукт не съществува или е неактивен.', 404);
        }

        $insert = $pdo->prepare("
            INSERT INTO product_variants (product_id, sku, label, price_eur, on_hand_qty, reserved_qty, allow_preorder)
            VALUES (:product_id, :sku, :label, :price, :on_hand, 0, :allow_preorder)
            RETURNING id
        ");
        $insert->execute([
            ':product_id' => $productId,
            ':sku' => $sku,
            ':label' => $label,
            ':price' => number_format($price, 2, '.', ''),
            ':on_hand' => $stock,
            ':allow_preorder' => $allowPreorder ? 'true' : 'false',
        ]);
        $variantId = (int)$insert->fetchColumn();

        if ($stock !== 0) {
            $movement = $pdo->prepare("
                INSERT INTO stock_movements (variant_id, delta_qty, reserved_delta_qty, reason, reference_id, stock_model_version)
                VALUES (:variant_id, :delta, 0, 'initial_stock', :reference, 1)
            ");
            $movement->execute([
                ':variant_id' => $variantId,
                ':delta' => $stock,
                ':reference' => 'VAR-' . $variantId,
            ]);
        }

        $pdo->commit();
        return ['product_id' => $productId, 'variant_id' => $variantId, 'sku' => $sku, 'on_hand_qty' => $stock, 'available_qty' => $stock];
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function setProductStockPolicy(PDO $pdo, array $input): array
{
    $productId = validateInteger($input['product_id'] ?? null, 'Продукт', 1, PHP_INT_MAX);
    $policy = validateStockPolicy($input['preorder_stock_policy'] ?? null);

    $pdo->beginTransaction();
    try {
        lockInventory($pdo);
        $productStmt = $pdo->prepare('SELECT id, preorder_stock_policy FROM products WHERE id = :id AND is_active = TRUE FOR UPDATE');
        $productStmt->execute([':id' => $productId]);
        $product = $productStmt->fetch();
        if (!$product) throw new ApiException('Продуктът не съществува или е неактивен.', 404);

        if ($policy === 'stock_only') {
            $pending = $pdo->prepare("
                SELECT COUNT(*)
                FROM order_items oi
                JOIN orders o ON o.id = oi.order_id
                JOIN product_variants v ON v.id = oi.variant_id
                WHERE v.product_id = :product_id
                  AND o.channel = 'preorder'
                  AND o.status = 'pending'
                  AND oi.reserved_quantity < oi.quantity
            ");
            $pending->execute([':product_id' => $productId]);
            if ((int)$pending->fetchColumn() > 0) {
                throw new ApiException('Не може да се изключи backorder, докато има чакащи поръчки с неосигурени количества за този продукт.', 409);
            }
        }

        $update = $pdo->prepare('UPDATE products SET preorder_stock_policy = :policy WHERE id = :id');
        $update->execute([':policy' => $policy, ':id' => $productId]);
        $pdo->commit();
        return ['product_id' => $productId, 'preorder_stock_policy' => $policy];
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function adjustStock(PDO $pdo, array $input, array $staff): array
{
    $variantId = validateInteger($input['variant_id'] ?? null, 'Вариант', 1, PHP_INT_MAX);
    $delta = validateInteger($input['delta_qty'] ?? null, 'Промяна на физическата наличност', -100000000, 100000000);
    if ($delta === 0) throw new ApiException('Корекцията трябва да е различна от нула.', 422);

    $reason = trim((string)($input['reason'] ?? ($delta > 0 ? 'restock' : 'adjustment')));
    if (($staff['role'] ?? '') === 'cashier') {
        if (!in_array($delta, [-1, 1], true)) {
            throw new ApiException('Касиер може да коригира наличност само с 1 брой наведнъж.', 403);
        }
        $reason = 'quick_adjust';
    } elseif (!in_array($reason, ['quick_adjust', 'restock', 'adjustment'], true)) {
        $reason = $delta > 0 ? 'restock' : 'adjustment';
    }

    $pdo->beginTransaction();
    try {
        lockInventory($pdo);
        $select = $pdo->prepare('SELECT on_hand_qty, reserved_qty FROM product_variants WHERE id = :id FOR UPDATE');
        $select->execute([':id' => $variantId]);
        $variant = $select->fetch();
        if (!$variant) throw new ApiException('Вариантът не съществува.', 404);

        $newOnHand = (int)$variant['on_hand_qty'] + $delta;
        $reserved = (int)$variant['reserved_qty'];
        if ($newOnHand < $reserved) {
            throw new ApiException("Корекцията би намалила физическата наличност под вече резервираните {$reserved} бр.", 409);
        }
        if ($newOnHand < 0 || $newOnHand > 2147483647) {
            throw new ApiException('Корекцията излиза извън допустимия диапазон.', 422);
        }
        if (($staff['role'] ?? '') === 'cashier' && $delta < 0 && ($newOnHand - $reserved) < 0) {
            throw new ApiException('Касиер не може да намалява свободната наличност под нулата.', 409);
        }

        $update = $pdo->prepare('UPDATE product_variants SET on_hand_qty = :qty, updated_at = NOW() WHERE id = :id');
        $update->execute([':qty' => $newOnHand, ':id' => $variantId]);

        $movement = $pdo->prepare("
            INSERT INTO stock_movements (variant_id, delta_qty, reserved_delta_qty, reason, reference_id, stock_model_version)
            VALUES (:variant_id, :delta, 0, :reason, :reference, 1)
        ");
        $movement->execute([
            ':variant_id' => $variantId,
            ':delta' => $delta,
            ':reason' => $reason,
            ':reference' => 'STAFF-' . (int)$staff['id'],
        ]);

        $allocation = $delta > 0 ? allocateFifoReservations($pdo) : ['allocated_quantity' => 0, 'pending_lines' => 0, 'pending_variants' => 0];
        $freshInventory = $pdo->prepare('SELECT on_hand_qty, reserved_qty, available_qty FROM product_variants WHERE id = :id');
        $freshInventory->execute([':id' => $variantId]);
        $inventoryAfterAllocation = $freshInventory->fetch();
        if (!$inventoryAfterAllocation) throw new ApiException('Вариантът не беше намерен след складовата корекция.', 404);
        $pdo->commit();

        return [
            'variant_id' => $variantId,
            'on_hand_qty' => (int)$inventoryAfterAllocation['on_hand_qty'],
            'reserved_qty' => (int)$inventoryAfterAllocation['reserved_qty'],
            'available_qty' => (int)$inventoryAfterAllocation['available_qty'],
            'allocated_quantity' => (int)$allocation['allocated_quantity'],
            'fifo_pending_lines' => (int)$allocation['pending_lines'],
            'fifo_pending_variants' => (int)$allocation['pending_variants'],
        ];
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function validateUuid(mixed $value, string $field): string
{
    $uuid = strtolower(trim((string)($value ?? '')));
    if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $uuid)) {
        throw new ApiException("Невалиден идентификатор за „{$field}“. Обнови страницата и опитай отново.", 422);
    }
    return $uuid;
}

function moneyToCents(mixed $value): int
{
    $text = trim((string)$value);
    if (!preg_match('/^\d+(?:\.\d{1,2})?$/', $text)) {
        throw new ApiException('Невалидна парична сума.', 422);
    }
    [$whole, $fraction] = array_pad(explode('.', $text, 2), 2, '');
    return ((int)$whole * 100) + (int)str_pad($fraction, 2, '0');
}

function getLatestPaymentForOrder(PDO $pdo, int $orderId): ?array
{
    $stmt = $pdo->prepare("
        SELECT id, payment_method, provider, status, amount_eur, currency,
               transaction_ref, provider_payment_id, error_code, error_message,
               fiscal_print_result, receipt_number, invoice_number, z_number,
               receipt_date, fiscal_warning, created_at, updated_at, completed_at
        FROM payments
        WHERE order_id = :order_id
        ORDER BY id DESC
        LIMIT 1
    ");
    $stmt->execute([':order_id' => $orderId]);
    $row = $stmt->fetch();
    if (!$row) return null;
    return [
        'id' => (int)$row['id'],
        'payment_method' => $row['payment_method'],
        'provider' => $row['provider'],
        'status' => $row['status'],
        'amount_eur' => (float)$row['amount_eur'],
        'currency' => trim((string)$row['currency']),
        'transaction_ref' => $row['transaction_ref'],
        'provider_payment_id' => $row['provider_payment_id'],
        'error_code' => $row['error_code'],
        'error_message' => $row['error_message'],
        'fiscal_print_result' => $row['fiscal_print_result'],
        'receipt_number' => $row['receipt_number'] !== null ? (int)$row['receipt_number'] : null,
        'invoice_number' => $row['invoice_number'] !== null ? (int)$row['invoice_number'] : null,
        'z_number' => $row['z_number'] !== null ? (int)$row['z_number'] : null,
        'receipt_date' => $row['receipt_date'],
        'fiscal_warning' => $row['fiscal_warning'],
        'created_at' => $row['created_at'],
        'updated_at' => $row['updated_at'],
        'completed_at' => $row['completed_at'],
    ];
}

function getOrderApiState(PDO $pdo, int $orderId): array
{
    $stmt = $pdo->prepare('SELECT id, order_number, channel, status, total_eur, payment_method, pos_tx_ref, pickup_code, customer_email FROM orders WHERE id = :id');
    $stmt->execute([':id' => $orderId]);
    $order = $stmt->fetch();
    if (!$order) throw new ApiException('Поръчката не е намерена.', 404);
    $payment = getLatestPaymentForOrder($pdo, $orderId);
    $state = [
        'id' => (int)$order['id'],
        'order_number' => $order['order_number'],
        'channel' => $order['channel'],
        'status' => $order['status'],
        'total_eur' => (float)$order['total_eur'],
        'payment_method' => $order['payment_method'],
        'pos_tx_ref' => $order['pos_tx_ref'],
        'payment' => $payment,
        'duplicate_request' => false,
    ];
    if ($order['channel'] === 'preorder') {
        $state['pickup_code'] = $order['pickup_code'];
        $state['email_notifications'] = mailEnabled() && !empty($order['customer_email']);
        $reservation = getOrderReservationState($pdo, $orderId);
        $state['ready_for_pickup'] = $reservation['ready_for_pickup'];
        $state['backordered_quantity'] = $reservation['backordered_quantity'];
    }
    return $state;
}

/**
 * Payment gateway entry point. The default mode is the real JSON-RPC adapter.
 * MOCK is available only when both POS_MODE=mock and POS_MOCK_ENABLED=1.
 */
function triggerPosGateway(
    string $amountEur,
    string $orderNumber,
    string $idempotencyKey,
    array $orderItems,
    string $paymentMethod
): array {
    $mode = strtolower(trim((string)(getenv('POS_MODE') ?: 'jsonrpc')));
    if ($mode === 'mock') {
        $mockEnabled = getenv('POS_MOCK_ENABLED');
        if ($mockEnabled === false || !in_array(strtolower(trim($mockEnabled)), ['1', 'true', 'yes', 'on'], true)) {
            throw new GatewayNotConfiguredException('MOCK POS не е разрешен. За тест използвай POS_MODE=mock и POS_MOCK_ENABLED=1.');
        }
        $ref = 'MOCK-POS-' . strtoupper(substr(hash('sha256', $idempotencyKey), 0, 12));
        return [
            'outcome' => 'approved',
            'provider' => 'mockpos',
            'mock' => true,
            'transaction_ref' => $ref,
            'provider_payment_id' => $ref,
            'amount_eur' => number_format((float)$amountEur, 2, '.', ''),
            'order_number' => $orderNumber,
            'message' => 'Mock одобрение - не е извършено реално плащане или фискално отпечатване.',
        ];
    }
    if ($mode !== 'jsonrpc') {
        throw new GatewayNotConfiguredException('Невалиден POS_MODE. Допустими стойности: jsonrpc или mock.');
    }
    loadPosAdapter();
    return PosJsonRpcGateway::charge($amountEur, $orderNumber, $orderItems, $paymentMethod);
}

function checkPosGatewayConnection(): array
{
    $mode = strtolower(trim((string)(getenv('POS_MODE') ?: 'jsonrpc')));
    if ($mode === 'mock') {
        $enabled = getenv('POS_MOCK_ENABLED');
        if ($enabled !== false && in_array(strtolower(trim($enabled)), ['1', 'true', 'yes', 'on'], true)) {
            return ['online' => true, 'mode' => 'mock', 'message' => 'MOCK POS е активен. Не е проверяван реален терминал.'];
        }
        throw new GatewayNotConfiguredException('MOCK POS не е разрешен.');
    }
    if ($mode !== 'jsonrpc') {
        throw new GatewayNotConfiguredException('Невалиден POS_MODE. Допустими стойности: jsonrpc или mock.');
    }
    loadPosAdapter();
    return PosJsonRpcGateway::healthCheck();
}

function releaseDeskCheckoutReservation(PDO $pdo, int $orderId, string $orderNumber): void
{
    // This function runs inside the caller's inventory-locked transaction.
    // Lock all order lines first, in a deterministic variant/item order.
    $itemsStmt = $pdo->prepare('
        SELECT id, variant_id, quantity, reserved_quantity
        FROM order_items
        WHERE order_id = :order_id
        ORDER BY variant_id, id
        FOR UPDATE
    ');
    $itemsStmt->execute([':order_id' => $orderId]);
    $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

    // Use UPDATE ... RETURNING rather than PDOStatement::rowCount().
    // This gives an explicit row-level confirmation from PostgreSQL and
    // avoids treating driver/trigger row-count behaviour as the source of truth.
    $releaseItem = $pdo->prepare('
        UPDATE order_items
        SET reserved_quantity = reserved_quantity - :quantity
        WHERE id = :item_id
          AND order_id = :order_id
          AND reserved_quantity >= :minimum_quantity
        RETURNING id, variant_id, reserved_quantity
    ');
    $releaseVariant = $pdo->prepare('
        UPDATE product_variants
        SET reserved_qty = reserved_qty - :quantity,
            updated_at = NOW()
        WHERE id = :variant_id
          AND reserved_qty >= :minimum_quantity
        RETURNING id, reserved_qty
    ');
    $movement = $pdo->prepare('
        INSERT INTO stock_movements
            (variant_id, delta_qty, reserved_delta_qty, reason, reference_id, stock_model_version)
        VALUES (:variant_id, 0, :delta, \'desk_payment_released\', :reference, 1)
    ');
    $diagnostic = $pdo->prepare('
        SELECT
            oi.id AS item_id,
            oi.quantity,
            oi.reserved_quantity AS item_reserved_quantity,
            v.id AS variant_id,
            v.reserved_qty AS variant_reserved_quantity,
            v.on_hand_qty
        FROM order_items oi
        JOIN product_variants v ON v.id = oi.variant_id
        WHERE oi.id = :item_id AND oi.order_id = :order_id
    ');

    foreach ($items as $item) {
        $reserved = (int)$item['reserved_quantity'];
        if ($reserved <= 0) {
            continue;
        }

        $itemId = (int)$item['id'];
        $variantId = (int)$item['variant_id'];

        // Release the order-line reservation first. If the variant aggregate
        // cannot be reduced afterwards, the caller rolls the whole transaction
        // back, so the two counters can never be committed out of sync.
        $releaseItem->execute([
            ':quantity' => $reserved,
            ':minimum_quantity' => $reserved,
            ':item_id' => $itemId,
            ':order_id' => $orderId,
        ]);
        $releasedLine = $releaseItem->fetch(PDO::FETCH_ASSOC);

        if (!$releasedLine) {
            $diagnostic->execute([':item_id' => $itemId, ':order_id' => $orderId]);
            $state = $diagnostic->fetch(PDO::FETCH_ASSOC) ?: [];
            $requestId = (string)($GLOBALS['APP_REQUEST_ID'] ?? bin2hex(random_bytes(8)));
            error_log('[Preorder reservation release ' . $requestId . '] Order line update returned no row. '
                . json_encode([
                    'order_id' => $orderId,
                    'order_number' => $orderNumber,
                    'item_id' => $itemId,
                    'variant_id' => $variantId,
                    'reserved_before' => $reserved,
                    'database_state' => $state,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            throw new ApiException(
                'Резервацията на ред от поръчката не може да бъде освободена заради несъответствие в складовите данни. Няма записана промяна. Диагностичен код: ' . $requestId,
                409,
                ['request_id' => $requestId]
            );
        }

        $releaseVariant->execute([
            ':quantity' => $reserved,
            ':minimum_quantity' => $reserved,
            ':variant_id' => $variantId,
        ]);
        $releasedVariant = $releaseVariant->fetch(PDO::FETCH_ASSOC);

        if (!$releasedVariant) {
            $diagnostic->execute([':item_id' => $itemId, ':order_id' => $orderId]);
            $state = $diagnostic->fetch(PDO::FETCH_ASSOC) ?: [];
            $requestId = (string)($GLOBALS['APP_REQUEST_ID'] ?? bin2hex(random_bytes(8)));
            error_log('[Preorder reservation release ' . $requestId . '] Variant reservation update returned no row. '
                . json_encode([
                    'order_id' => $orderId,
                    'order_number' => $orderNumber,
                    'item_id' => $itemId,
                    'variant_id' => $variantId,
                    'reserved_before' => $reserved,
                    'database_state' => $state,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            throw new ApiException(
                'Общата складова резервация не съответства на резервацията в поръчката. Операцията е отменена без записана промяна. Диагностичен код: ' . $requestId,
                409,
                ['request_id' => $requestId]
            );
        }

        $movement->execute([
            ':variant_id' => $variantId,
            ':delta' => -$reserved,
            ':reference' => $orderNumber,
        ]);
    }
}

function completeApprovedPayment(PDO $pdo, array $payment, array $order, ?int $staffId, ?string $transactionRef, bool $manualResolution = false, array $gatewayMeta = []): void
{
    $orderId = (int)$order['id'];
    $itemsStmt = $pdo->prepare('SELECT id, variant_id, quantity, reserved_quantity FROM order_items WHERE order_id = :order_id ORDER BY variant_id, id FOR UPDATE');
    $itemsStmt->execute([':order_id' => $orderId]);
    $items = $itemsStmt->fetchAll();
    if ($items === []) throw new ApiException('Поръчката няма артикули.', 409);

    $updateVariant = $pdo->prepare("
        UPDATE product_variants
        SET on_hand_qty = on_hand_qty - :quantity_subtract,
            reserved_qty = reserved_qty - :reserved_subtract,
            updated_at = NOW()
        WHERE id = :variant_id
          AND on_hand_qty >= :quantity_check
          AND reserved_qty >= :reserved_check
    ");
    $movement = $pdo->prepare("
        INSERT INTO stock_movements (variant_id, delta_qty, reserved_delta_qty, reason, reference_id, stock_model_version)
        VALUES (:variant_id, :delta, :reserved_delta, :reason, :reference, 1)
    ");

    foreach ($items as $item) {
        $quantity = (int)$item['quantity'];
        $reserved = (int)$item['reserved_quantity'];
        if ($reserved !== $quantity) {
            throw new ApiException('Поръчката не е осигурена изцяло. Плащането не може да бъде приключено.', 409);
        }
        $variantId = (int)$item['variant_id'];
        $updateVariant->execute([
            ':quantity_subtract' => $quantity,
            ':quantity_check' => $quantity,
            ':reserved_subtract' => $reserved,
            ':reserved_check' => $reserved,
            ':variant_id' => $variantId,
        ]);
        if ($updateVariant->rowCount() !== 1) {
            throw new ApiException('Физическата или резервираната наличност се е променила. Необходимо е ръчно сверяване.', 409);
        }
        $movement->execute([
            ':variant_id' => $variantId,
            ':delta' => -$quantity,
            ':reserved_delta' => -$reserved,
            ':reason' => $order['channel'] === 'desk' ? 'desk_sale' : 'preorder_fulfilled',
            ':reference' => (string)$order['order_number'],
        ]);
    }

    $updatePayment = $pdo->prepare("
        UPDATE payments
        SET status = 'approved',
            transaction_ref = COALESCE(:transaction_ref, transaction_ref),
            provider_payment_id = COALESCE(:provider_payment_id, provider_payment_id),
            fiscal_print_result = COALESCE(:fiscal_print_result, fiscal_print_result),
            receipt_number = COALESCE(:receipt_number, receipt_number),
            invoice_number = COALESCE(:invoice_number, invoice_number),
            z_number = COALESCE(:z_number, z_number),
            receipt_date = COALESCE(:receipt_date, receipt_date),
            fiscal_warning = COALESCE(:fiscal_warning, fiscal_warning),
            error_code = NULL,
            error_message = NULL,
            resolved_by = CASE WHEN :manual_resolution_user THEN :staff_id ELSE resolved_by END,
            resolution_note = CASE WHEN :manual_resolution_note THEN 'Одобрено след ръчна сверка с терминала.' ELSE resolution_note END,
            response_payload = COALESCE(response_payload, '{}'::jsonb) || CAST(:response_payload AS jsonb),
            updated_at = NOW(),
            completed_at = NOW()
        WHERE id = :payment_id AND status IN ('processing', 'unknown', 'initiated')
    ");
    $updatePayment->execute([
        ':transaction_ref' => $transactionRef,
        ':provider_payment_id' => $gatewayMeta['provider_payment_id'] ?? null,
        ':fiscal_print_result' => $gatewayMeta['fiscal_print_result'] ?? null,
        ':receipt_number' => isset($gatewayMeta['receipt_number']) ? (int)$gatewayMeta['receipt_number'] : null,
        ':invoice_number' => isset($gatewayMeta['invoice_number']) ? (int)$gatewayMeta['invoice_number'] : null,
        ':z_number' => isset($gatewayMeta['z_number']) ? (int)$gatewayMeta['z_number'] : null,
        ':receipt_date' => $gatewayMeta['receipt_date'] ?? null,
        ':fiscal_warning' => $gatewayMeta['fiscal_warning'] ?? null,
        ':manual_resolution_user' => $manualResolution ? 'true' : 'false',
        ':manual_resolution_note' => $manualResolution ? 'true' : 'false',
        ':staff_id' => $staffId,
        ':response_payload' => json_encode(
            ($gatewayMeta['response_payload'] ?? []) + ['manually_reconciled' => $manualResolution],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ),
        ':payment_id' => (int)$payment['id'],
    ]);
    if ($updatePayment->rowCount() !== 1) throw new ApiException('Платежният опит вече е променен. Обнови данните.', 409);

    $updateOrder = $pdo->prepare("
        UPDATE orders
        SET status = 'paid',
            payment_method = :payment_method,
            pos_tx_ref = COALESCE(:transaction_ref, pos_tx_ref)
        WHERE id = :id AND status = 'pending'
    ");
    $updateOrder->execute([
        ':payment_method' => $payment['payment_method'],
        ':transaction_ref' => $payment['payment_method'] === 'pos_terminal' ? $transactionRef : null,
        ':id' => $orderId,
    ]);
    if ($updateOrder->rowCount() !== 1) throw new ApiException('Поръчката вече не е в статус pending.', 409);
    enqueueOrderNotification($pdo, $orderId, 'paid');
}

function processPaymentAttempt(PDO $pdo, int $orderId, string $paymentMethod, string $idempotencyKey, array $staff): array
{
    if (!in_array($paymentMethod, ['cash', 'pos_terminal'], true)) {
        throw new ApiException('Невалиден метод на плащане.', 422);
    }
    $gatewayMode = strtolower(trim((string)(getenv('POS_MODE') ?: 'jsonrpc')));
    $provider = $gatewayMode === 'mock' ? 'mockpos' : 'pos';
    $paymentId = 0;
    $paymentAmount = '0.00';
    $orderNumber = '';
    $receiptItems = [];

    // Phase A: validate and persist a processing attempt before contacting POS.
    $pdo->beginTransaction();
    try {
        lockInventory($pdo);

        $sameKey = $pdo->prepare('SELECT id, order_id, payment_method, status FROM payments WHERE idempotency_key = :key FOR UPDATE');
        $sameKey->execute([':key' => $idempotencyKey]);
        $existingAttempt = $sameKey->fetch();
        if ($existingAttempt) {
            if ((int)$existingAttempt['order_id'] !== $orderId || $existingAttempt['payment_method'] !== $paymentMethod) {
                throw new ApiException('Този idempotency ключ вече е използван за друга операция.', 409);
            }
            $pdo->commit();
            $state = getOrderApiState($pdo, $orderId);
            $state['duplicate_payment_request'] = true;
            return $state;
        }

        $orderStmt = $pdo->prepare('SELECT id, order_number, channel, status, total_eur FROM orders WHERE id = :id FOR UPDATE');
        $orderStmt->execute([':id' => $orderId]);
        $order = $orderStmt->fetch();
        if (!$order) throw new ApiException('Поръчката не е намерена.', 404);
        if ($order['status'] !== 'pending') throw new ApiException('Само чакаща поръчка може да бъде платена.', 409);

        $active = $pdo->prepare("SELECT id, status FROM payments WHERE order_id = :order_id AND status IN ('initiated', 'processing', 'unknown') ORDER BY id DESC LIMIT 1 FOR UPDATE");
        $active->execute([':order_id' => $orderId]);
        $activeAttempt = $active->fetch();
        if ($activeAttempt) {
            throw new ApiException('Има плащане с неясен или незавършен резултат. Не стартирай ново плащане, преди да бъде проверено.', 409, [
                'payment_id' => (int)$activeAttempt['id'],
                'payment_status' => $activeAttempt['status'],
            ]);
        }

        $itemsStmt = $pdo->prepare("
            SELECT oi.id, oi.variant_id, oi.quantity, oi.reserved_quantity, oi.unit_price_eur,
                   COALESCE(oi.sku_snapshot, v.sku) AS sku,
                   COALESCE(oi.variant_label_snapshot, v.label) AS variant_label,
                   COALESCE(oi.product_name_snapshot, p.name) AS product_name
            FROM order_items oi
            JOIN product_variants v ON v.id = oi.variant_id
            JOIN products p ON p.id = v.product_id
            WHERE oi.order_id = :order_id
            ORDER BY oi.variant_id, oi.id
            FOR UPDATE OF oi
        ");
        $itemsStmt->execute([':order_id' => $orderId]);
        $items = $itemsStmt->fetchAll();
        if ($items === []) throw new ApiException('Поръчката няма артикули.', 409);
        foreach ($items as $receiptItem) {
            $receiptItems[] = [
                'product_name' => (string)$receiptItem['product_name'],
                'variant_label' => (string)$receiptItem['variant_label'],
                'sku' => (string)$receiptItem['sku'],
                'unit_price_eur' => (float)$receiptItem['unit_price_eur'],
                'quantity' => (int)$receiptItem['quantity'],
            ];
        }

        if ($order['channel'] === 'preorder') {
            foreach ($items as $item) {
                if ((int)$item['reserved_quantity'] !== (int)$item['quantity']) {
                    throw new ApiException('Поръчката не е осигурена изцяло. Необходимо е да пристигнат още ' . ((int)$item['quantity'] - (int)$item['reserved_quantity']) . ' бр.', 409);
                }
            }
        } else {
            // Desk checkout temporarily reserves stock during payment. It is
            // released on a known decline/failure and kept on an unknown result.
            foreach ($items as $item) {
                $needed = (int)$item['quantity'] - (int)$item['reserved_quantity'];
                if ($needed <= 0) continue;
                $variantStmt = $pdo->prepare('SELECT on_hand_qty, reserved_qty FROM product_variants WHERE id = :id FOR UPDATE');
                $variantStmt->execute([':id' => (int)$item['variant_id']]);
                $variant = $variantStmt->fetch();
                if (!$variant) throw new ApiException('Вариант от поръчката не съществува.', 409);
                $available = (int)$variant['on_hand_qty'] - (int)$variant['reserved_qty'];
                if ($available < $needed) throw new ApiException('Недостатъчна свободна наличност при приключване на продажбата на място.', 409);
                $reserve = $pdo->prepare('UPDATE product_variants SET reserved_qty = reserved_qty + :qty, updated_at = NOW() WHERE id = :id');
                $reserve->execute([':qty' => $needed, ':id' => (int)$item['variant_id']]);
                $reserveLine = $pdo->prepare('UPDATE order_items SET reserved_quantity = reserved_quantity + :qty WHERE id = :id');
                $reserveLine->execute([':qty' => $needed, ':id' => (int)$item['id']]);
                $movement = $pdo->prepare("
                    INSERT INTO stock_movements (variant_id, delta_qty, reserved_delta_qty, reason, reference_id, stock_model_version)
                    VALUES (:variant_id, 0, :delta, 'desk_checkout_reserved', :reference, 1)
                ");
                $movement->execute([
                    ':variant_id' => (int)$item['variant_id'],
                    ':delta' => $needed,
                    ':reference' => (string)$order['order_number'],
                ]);
            }
        }

        $paymentAmount = number_format((float)$order['total_eur'], 2, '.', '');
        $orderNumber = (string)$order['order_number'];
        $insert = $pdo->prepare("
            INSERT INTO payments (
                order_id, payment_method, provider, status, amount_eur,
                currency, idempotency_key, created_by
            ) VALUES (
                :order_id, :payment_method, :provider, 'processing', :amount,
                'EUR', :idempotency_key, :created_by
            ) RETURNING id
        ");
        $insert->execute([
            ':order_id' => $orderId,
            ':payment_method' => $paymentMethod,
            ':provider' => $provider,
            ':amount' => $paymentAmount,
            ':idempotency_key' => $idempotencyKey,
            ':created_by' => (int)$staff['id'],
        ]);
        $paymentId = (int)$insert->fetchColumn();
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }

    // Phase B: every desk payment, including Cash, goes through the fiscal
    // register. Cash uses PAYMENT_CASH; card uses PAYMENT_CARD.
    // The POS may take up to POS_TIMEOUT_SECONDS (180 s default). Keep PHP alive
    // for that long and release the session lock so other staff requests are not blocked.
    @set_time_limit(240);
    ignore_user_abort(true);
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    try {
        $gatewayResult = triggerPosGateway($paymentAmount, $orderNumber, $idempotencyKey, $receiptItems, $paymentMethod);
    } catch (PosGatewayException $error) {
        $gatewayResult = [
            'outcome' => $error->outcome,
            'provider' => $provider,
            'error_code' => $error->errorCode,
            'message' => $error->getMessage(),
            'response' => $error->metadata,
        ];
        error_log('[Preorder payment ' . $paymentId . '] POS gateway: ' . $error->errorCode . ' ' . $error->getMessage());
    } catch (GatewayNotConfiguredException $error) {
        $gatewayResult = [
            'outcome' => 'failed',
            'provider' => $provider,
            'error_code' => 'POS_NOT_CONFIGURED',
            'message' => $error->getMessage(),
        ];
    } catch (Throwable $error) {
        // Once PrintReceipt may have been sent, a transport/runtime error is
        // ambiguous. Never retry a tender automatically.
        $gatewayResult = [
            'outcome' => 'unknown',
            'provider' => $provider,
            'error_code' => 'POS_RESULT_UNKNOWN',
            'message' => 'Не може да се потвърди резултатът от POS. Провери терминала преди нов опит.',
        ];
        error_log('[Preorder payment ' . $paymentId . '] POS exception: ' . $error->getMessage());
    }

    // Validate the gateway's approved response before marking the order paid.
    if (($gatewayResult['outcome'] ?? '') === 'approved') {
        try {
            $amountMatches = isset($gatewayResult['amount_eur'])
                && moneyToCents($gatewayResult['amount_eur']) === moneyToCents($paymentAmount);
            $orderMatches = isset($gatewayResult['order_number'])
                && hash_equals($orderNumber, (string)$gatewayResult['order_number']);
            $referenceValid = isset($gatewayResult['transaction_ref'])
                && trim((string)$gatewayResult['transaction_ref']) !== '';
            if (!$amountMatches || !$orderMatches || !$referenceValid) {
                $gatewayResult = [
                    'outcome' => 'unknown',
                    'error_code' => 'POS_RESPONSE_MISMATCH',
                    'message' => 'Полученият отговор не съвпада с поръчката или сумата. Необходимо е ръчно сверяване.',
                    'response' => ['amount_matches' => $amountMatches, 'order_matches' => $orderMatches, 'reference_valid' => $referenceValid],
                ];
            }
        } catch (Throwable) {
            $gatewayResult = [
                'outcome' => 'unknown',
                'error_code' => 'POS_RESPONSE_INVALID',
                'message' => 'POS върна невалидни данни. Необходимо е ръчно сверяване.',
            ];
        }
    }

    // Phase C: payment and inventory are finalized atomically.
    try {
        $pdo->beginTransaction();
        lockInventory($pdo);

        $paymentStmt = $pdo->prepare('SELECT * FROM payments WHERE id = :id FOR UPDATE');
        $paymentStmt->execute([':id' => $paymentId]);
        $payment = $paymentStmt->fetch();
        if (!$payment) throw new ApiException('Платежният опит не е намерен.', 404);

        $orderStmt = $pdo->prepare('SELECT id, order_number, channel, status FROM orders WHERE id = :id FOR UPDATE');
        $orderStmt->execute([':id' => $orderId]);
        $order = $orderStmt->fetch();
        if (!$order) throw new ApiException('Поръчката не е намерена при приключване на плащането.', 404);

        if (in_array($payment['status'], ['approved', 'declined', 'failed', 'unknown'], true)) {
            $pdo->commit();
            return getOrderApiState($pdo, $orderId);
        }

        $outcome = (string)($gatewayResult['outcome'] ?? 'unknown');
        if (!in_array($outcome, ['approved', 'declined', 'failed', 'unknown'], true)) $outcome = 'unknown';

        $safePayload = [
            'gateway' => $gatewayResult['provider'] ?? $provider,
            'mock' => (bool)($gatewayResult['mock'] ?? false),
            'message' => (string)($gatewayResult['message'] ?? ''),
            'order_number' => $gatewayResult['order_number'] ?? null,
            'amount_eur' => $gatewayResult['amount_eur'] ?? null,
        ];
        if (isset($gatewayResult['response']) && is_array($gatewayResult['response'])) {
            $safePayload['response'] = $gatewayResult['response'];
        }
        if (isset($gatewayResult['response_payload']) && is_array($gatewayResult['response_payload'])) {
            $safePayload['fiscal'] = $gatewayResult['response_payload'];
        }

        if ($outcome === 'approved') {
            if ($order['status'] !== 'pending') throw new ApiException('Поръчката вече не е чакаща.', 409);
            $transactionRef = (string)$gatewayResult['transaction_ref'];
            completeApprovedPayment($pdo, $payment, $order, (int)$staff['id'], $transactionRef, false, $gatewayResult);
            $update = $pdo->prepare("UPDATE payments SET response_payload = COALESCE(response_payload, '{}'::jsonb) || CAST(:payload AS jsonb), updated_at = NOW() WHERE id = :id");
            $update->execute([
                ':payload' => json_encode($safePayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ':id' => $paymentId,
            ]);
        } else {
            if ($order['channel'] === 'desk' && in_array($outcome, ['declined', 'failed'], true)) {
                releaseDeskCheckoutReservation($pdo, $orderId, (string)$order['order_number']);
                allocateFifoReservations($pdo);
            }
            $update = $pdo->prepare("
                UPDATE payments
                SET status = :status,
                    error_code = :error_code,
                    error_message = :error_message,
                    provider_payment_id = COALESCE(:provider_payment_id, provider_payment_id),
                    transaction_ref = COALESCE(:transaction_ref, transaction_ref),
                    fiscal_print_result = COALESCE(:fiscal_print_result, fiscal_print_result),
                    receipt_number = COALESCE(:receipt_number, receipt_number),
                    invoice_number = COALESCE(:invoice_number, invoice_number),
                    z_number = COALESCE(:z_number, z_number),
                    receipt_date = COALESCE(:receipt_date, receipt_date),
                    fiscal_warning = COALESCE(:fiscal_warning, fiscal_warning),
                    response_payload = COALESCE(response_payload, '{}'::jsonb) || CAST(:payload AS jsonb),
                    updated_at = NOW(),
                    completed_at = CASE WHEN :final_status THEN NOW() ELSE NULL END
                WHERE id = :id AND status = 'processing'
            ");
            $update->execute([
                ':status' => $outcome,
                ':error_code' => isset($gatewayResult['error_code']) ? substr((string)$gatewayResult['error_code'], 0, 64) : null,
                ':error_message' => isset($gatewayResult['message']) ? substr((string)$gatewayResult['message'], 0, 500) : null,
                ':provider_payment_id' => $gatewayResult['provider_payment_id'] ?? null,
                ':transaction_ref' => $gatewayResult['transaction_ref'] ?? null,
                ':fiscal_print_result' => $gatewayResult['fiscal_print_result'] ?? null,
                ':receipt_number' => isset($gatewayResult['receipt_number']) ? (int)$gatewayResult['receipt_number'] : null,
                ':invoice_number' => isset($gatewayResult['invoice_number']) ? (int)$gatewayResult['invoice_number'] : null,
                ':z_number' => isset($gatewayResult['z_number']) ? (int)$gatewayResult['z_number'] : null,
                ':receipt_date' => $gatewayResult['receipt_date'] ?? null,
                ':fiscal_warning' => $gatewayResult['fiscal_warning'] ?? null,
                ':payload' => json_encode($safePayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ':final_status' => in_array($outcome, ['declined', 'failed'], true) ? 'true' : 'false',
                ':id' => $paymentId,
            ]);
        }
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        // If the gateway approved but DB finalization failed, never retry POS
        // automatically. Keep the inventory reserved and flag the attempt.
        try {
            $mark = $pdo->prepare("
                UPDATE payments
                SET status = 'unknown', error_code = 'FINALIZATION_FAILED',
                    error_message = 'Резултатът от плащането не може да бъде записан автоматично. Не стартирай нов опит; провери терминала и извърши сверка.',
                    updated_at = NOW()
                WHERE id = :id AND status IN ('initiated', 'processing')
            ");
            $mark->execute([':id' => $paymentId]);
        } catch (Throwable $markError) {
            error_log('[Preorder payment ' . $paymentId . '] Could not mark unknown: ' . $markError->getMessage());
        }
        error_log('[Preorder payment ' . $paymentId . '] Finalization failed: ' . $error->getMessage());
        return [
            'id' => $orderId,
            'order_number' => $orderNumber,
            'status' => 'pending',
            'payment' => [
                'id' => $paymentId,
                'payment_method' => $paymentMethod,
                'provider' => $provider,
                'status' => 'unknown',
                'error_message' => 'Резултатът от плащането изисква ръчна сверка. Не опитвай повторно.',
            ],
            'payment_status' => 'unknown',
            'collected' => false,
        ];
    }

    return getOrderApiState($pdo, $orderId);
}

function createOrder(PDO $pdo, array $input, ?array $staff): array
{
    $channel = (string)($input['channel'] ?? '');
    if (!in_array($channel, ['preorder', 'desk'], true)) throw new ApiException('Невалиден канал на поръчката.', 422);
    if ($channel === 'desk' && !$staff) throw new ApiException('Продажба на място изисква служебен достъп.', 401);

    $requestKey = validateUuid($input['request_key'] ?? null, 'създаване на поръчка');
    $paymentMethod = $channel === 'preorder' ? 'pay_later' : (string)($input['payment_method'] ?? 'cash');
    if ($channel === 'desk' && !in_array($paymentMethod, ['cash', 'pos_terminal'], true)) throw new ApiException('Невалиден метод на плащане при продажба на място.', 422);
    $paymentKey = $channel === 'desk' ? validateUuid($input['payment_idempotency_key'] ?? null, 'плащане') : null;

    // Return the original order when the browser retries a lost create response.
    $existingStmt = $pdo->prepare('SELECT id, channel, status FROM orders WHERE request_key = :request_key');
    $existingStmt->execute([':request_key' => $requestKey]);
    $existing = $existingStmt->fetch();
    if ($existing) {
        if ($existing['channel'] !== $channel) throw new ApiException('Ключът за създаване вече принадлежи на друга поръчка.', 409);
        if ($channel === 'desk' && $existing['status'] === 'pending') {
            return processPaymentAttempt($pdo, (int)$existing['id'], $paymentMethod, (string)$paymentKey, $staff);
        }
        $state = getOrderApiState($pdo, (int)$existing['id']);
        $state['duplicate_request'] = true;
        return $state;
    }

    $customerName = validateText($input['customer_name'] ?? '', 'Име', 160);
    $customerContact = validateText($input['customer_contact'] ?? '', 'Контакт', 160);
    $customerEmail = $channel === 'preorder' ? validateOptionalEmail($input['customer_email'] ?? '', 'Имейл') : '';
    $rawItems = $input['items'] ?? null;
    if (!is_array($rawItems) || $rawItems === []) throw new ApiException('Количката е празна.', 422);
    if (count($rawItems) > 100) throw new ApiException('Твърде много редове в една поръчка.', 422);

    $quantities = [];
    foreach ($rawItems as $item) {
        if (!is_array($item)) throw new ApiException('Невалиден артикул в количката.', 422);
        $variantId = validateInteger($item['variant_id'] ?? null, 'Вариант', 1, PHP_INT_MAX);
        $quantity = validateInteger($item['quantity'] ?? null, 'Количество', 1, 100000);
        $quantities[$variantId] = ($quantities[$variantId] ?? 0) + $quantity;
        if ($quantities[$variantId] > 100000) throw new ApiException('Количеството за един вариант е твърде голямо.', 422);
    }
    ksort($quantities, SORT_NUMERIC);

    if ($channel === 'preorder') runFifoAllocator($pdo);

    $orderId = 0;
    $orderNumber = '';
    $total = 0.0;
    $pdo->beginTransaction();
    try {
        lockInventory($pdo);
        // Re-check after acquiring the global lock to handle parallel requests.
        $existingStmt = $pdo->prepare('SELECT id, channel, status FROM orders WHERE request_key = :request_key FOR UPDATE');
        $existingStmt->execute([':request_key' => $requestKey]);
        $existing = $existingStmt->fetch();
        if ($existing) {
            if ($existing['channel'] !== $channel) throw new ApiException('Ключът за създаване вече принадлежи на друга поръчка.', 409);
            $orderId = (int)$existing['id'];
            $pdo->commit();
            if ($channel === 'desk' && $existing['status'] === 'pending') {
                return processPaymentAttempt($pdo, $orderId, $paymentMethod, (string)$paymentKey, $staff);
            }
            $state = getOrderApiState($pdo, $orderId);
            $state['duplicate_request'] = true;
            return $state;
        }

        if ($channel === 'preorder') {
            $settings = $pdo->query('SELECT preorder_active, storefront_enabled FROM store_settings WHERE id = 1 FOR SHARE')->fetch();
            if (!pgBool($settings['storefront_enabled'] ?? true)) {
                throw new ApiException('Магазинът временно не приема онлайн поръчки. Очаквайте ни скоро!', 409);
            }
            if (!pgBool($settings['preorder_active'] ?? false)) throw new ApiException('Pre-order режимът е приключил. Поръчки се приемат само на място.', 409);
        }

        $variantStmt = $pdo->prepare("
            SELECT v.id, v.price_eur, v.on_hand_qty, v.reserved_qty, v.allow_preorder,
                   v.sku, v.label AS variant_label, p.name AS product_name,
                   p.preorder_stock_policy
            FROM product_variants v
            JOIN products p ON p.id = v.product_id
            WHERE v.id = :id AND p.is_active = TRUE AND v.is_active = TRUE
            FOR UPDATE OF v
        ");
        $lockedItems = [];
        foreach ($quantities as $variantId => $quantity) {
            $variantStmt->execute([':id' => $variantId]);
            $variant = $variantStmt->fetch();
            if (!$variant) throw new ApiException("Вариант #{$variantId} не е намерен или продуктът е неактивен.", 404);
            if ($channel === 'preorder' && !pgBool($variant['allow_preorder'])) throw new ApiException("Вариант #{$variantId} не позволява Pre-order.", 409);
            $available = (int)$variant['on_hand_qty'] - (int)$variant['reserved_qty'];
            $policy = (string)$variant['preorder_stock_policy'];
            if ($channel === 'desk' && $available < $quantity) throw new ApiException("Недостатъчна свободна наличност за вариант #{$variantId} (свободни: {$available}).", 409);
            if ($channel === 'preorder' && $policy === 'stock_only') {
                // Older demand for this same variant has already been allocated by FIFO.
                if ($available < $quantity) throw new ApiException("Недостатъчна свободна наличност за вариант #{$variantId}. Продуктът е в режим „Само налични количества“.", 409);
            }
            $unitPrice = (float)$variant['price_eur'];
            $total += $unitPrice * $quantity;
            $lockedItems[] = [
                'variant_id' => (int)$variantId,
                'quantity' => $quantity,
                'unit_price_eur' => $unitPrice,
                'product_name_snapshot' => (string)$variant['product_name'],
                'variant_label_snapshot' => (string)$variant['variant_label'],
                'sku_snapshot' => (string)$variant['sku'],
            ];
        }

        // No global order blocker: stock-only lines are validated against their
        // own variant's available quantity above, after older lines for that
        // same variant have been allocated by the per-variant FIFO allocator.

        $total = round($total, 2);
        if (!is_finite($total) || $total > 99999999.99) throw new ApiException('Общата сума на поръчката надвишава допустимия лимит.', 422);
        $orderNumber = createOrderNumber($pdo, $channel);
        $pickupCode = $channel === 'preorder' ? generatePickupCode($pdo) : null;
        $insertOrder = $pdo->prepare("
            INSERT INTO orders (order_number, request_key, channel, status, customer_name, customer_contact, customer_email, payment_method, total_eur, pickup_code)
            VALUES (:number, :request_key, :channel, 'pending', :customer_name, :customer_contact, :customer_email, :payment_method, :total, :pickup_code)
            RETURNING id
        ");
        $insertOrder->execute([
            ':number' => $orderNumber,
            ':request_key' => $requestKey,
            ':channel' => $channel,
            ':customer_name' => $customerName !== '' ? $customerName : ($channel === 'desk' ? 'Клиент на място' : null),
            ':customer_contact' => $customerContact !== '' ? $customerContact : null,
            ':customer_email' => $customerEmail !== '' ? $customerEmail : null,
            ':payment_method' => $channel === 'preorder' ? 'pay_later' : null,
            ':total' => number_format($total, 2, '.', ''),
            ':pickup_code' => $pickupCode,
        ]);
        $orderId = (int)$insertOrder->fetchColumn();

        $insertItem = $pdo->prepare('INSERT INTO order_items (order_id, variant_id, quantity, unit_price_eur, reserved_quantity, product_name_snapshot, variant_label_snapshot, sku_snapshot) VALUES (:order_id, :variant_id, :quantity, :price, :reserved, :product_name, :variant_label, :sku)');
        $reserveVariant = $pdo->prepare('UPDATE product_variants SET reserved_qty = reserved_qty + :quantity, updated_at = NOW() WHERE id = :variant_id');
        $reserveMovement = $pdo->prepare("
            INSERT INTO stock_movements (variant_id, delta_qty, reserved_delta_qty, reason, reference_id, stock_model_version)
            VALUES (:variant_id, 0, :delta, 'desk_checkout_reserved', :reference, 1)
        ");
        foreach ($lockedItems as $item) {
            $reserved = $channel === 'desk' ? $item['quantity'] : 0;
            $insertItem->execute([
                ':order_id' => $orderId,
                ':variant_id' => $item['variant_id'],
                ':quantity' => $item['quantity'],
                ':price' => number_format($item['unit_price_eur'], 2, '.', ''),
                ':reserved' => $reserved,
                ':product_name' => $item['product_name_snapshot'],
                ':variant_label' => $item['variant_label_snapshot'],
                ':sku' => $item['sku_snapshot'],
            ]);
            if ($channel === 'desk') {
                $reserveVariant->execute([':quantity' => $reserved, ':variant_id' => $item['variant_id']]);
                $reserveMovement->execute([
                    ':variant_id' => $item['variant_id'],
                    ':delta' => $reserved,
                    ':reference' => $orderNumber,
                ]);
            }
        }

        if ($channel === 'preorder') {
            allocateFifoReservations($pdo);
            foreach ($lockedItems as $item) {
                $policyCheck = $pdo->prepare("
                    SELECT p.preorder_stock_policy, oi.quantity, oi.reserved_quantity
                    FROM order_items oi
                    JOIN product_variants v ON v.id = oi.variant_id
                    JOIN products p ON p.id = v.product_id
                    WHERE oi.order_id = :order_id AND oi.variant_id = :variant_id
                ");
                $policyCheck->execute([':order_id' => $orderId, ':variant_id' => $item['variant_id']]);
                $line = $policyCheck->fetch();
                if ($line && $line['preorder_stock_policy'] === 'stock_only' && (int)$line['reserved_quantity'] !== (int)$line['quantity']) {
                    throw new ApiException('Наличността е променена или е заета от по-стара резервация. Опитай отново.', 409);
                }
            }
            enqueueOrderNotification($pdo, $orderId, 'created');
            enqueueStaffNewOrderNotification($pdo, $orderId);
            // The confirmation already states that the order is ready; do not send a second message.
            if (getOrderReservationState($pdo, $orderId)['ready_for_pickup']) enqueueOrderNotification($pdo, $orderId, 'ready', true);
        }

        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }

    if ($channel === 'desk') {
        return processPaymentAttempt($pdo, $orderId, $paymentMethod, (string)$paymentKey, $staff);
    }

    $state = getOrderApiState($pdo, $orderId);
    $reservation = getOrderReservationState($pdo, $orderId);
    $state['ready_for_pickup'] = $reservation['ready_for_pickup'];
    $state['backordered_quantity'] = $reservation['backordered_quantity'];
    return $state;
}

function payOrder(PDO $pdo, array $input, array $staff): array
{
    $orderId = validateInteger($input['order_id'] ?? null, 'Поръчка', 1, PHP_INT_MAX);
    $paymentMethod = (string)($input['payment_method'] ?? 'cash');
    $idempotencyKey = validateUuid($input['idempotency_key'] ?? null, 'платежна операция');
    return processPaymentAttempt($pdo, $orderId, $paymentMethod, $idempotencyKey, $staff);
}

function resolvePayment(PDO $pdo, array $input, array $staff): array
{
    $paymentId = validateInteger($input['payment_id'] ?? null, 'Платежен опит', 1, PHP_INT_MAX);
    $decision = (string)($input['decision'] ?? '');
    if (!in_array($decision, ['approved', 'declined'], true)) throw new ApiException('Невалидно решение за ръчна сверка.', 422);
    $transactionRef = validateText($input['transaction_ref'] ?? '', 'POS референция', 120, false);
    $note = validateText($input['note'] ?? '', 'Бележка', 500);

    $pdo->beginTransaction();
    try {
        lockInventory($pdo);
        $paymentStmt = $pdo->prepare('SELECT * FROM payments WHERE id = :id FOR UPDATE');
        $paymentStmt->execute([':id' => $paymentId]);
        $payment = $paymentStmt->fetch();
        if (!$payment) throw new ApiException('Платежният опит не е намерен.', 404);
        if (!in_array($payment['status'], ['unknown', 'processing'], true)) throw new ApiException('Само платежен опит с неясен или заседнал резултат може да бъде сверяван ръчно.', 409);
        if ($payment['status'] === 'processing') {
            $updatedAt = strtotime((string)$payment['updated_at']);
            if ($updatedAt !== false && $updatedAt > (time() - 120)) {
                throw new ApiException('Плащането все още може да е в процес. Изчакай поне 2 минути и провери терминала преди ръчна сверка.', 409);
            }
        }

        $orderStmt = $pdo->prepare('SELECT id, order_number, channel, status FROM orders WHERE id = :id FOR UPDATE');
        $orderStmt->execute([':id' => (int)$payment['order_id']]);
        $order = $orderStmt->fetch();
        if (!$order || $order['status'] !== 'pending') throw new ApiException('Поръчката вече не е чакаща.', 409);

        if ($decision === 'approved') {
            if ($payment['provider'] === 'pos' || $payment['payment_method'] === 'pos_terminal') {
                if ($transactionRef === '') throw new ApiException('За POS одобрение е задължителна потвърдена фискална референция от терминала.', 422);
                $duplicateRef = $pdo->prepare('SELECT id FROM payments WHERE transaction_ref = :ref AND id <> :id LIMIT 1');
                $duplicateRef->execute([':ref' => $transactionRef, ':id' => $paymentId]);
                if ($duplicateRef->fetch()) throw new ApiException('Тази POS референция вече е записана.', 409);
            } elseif ($payment['payment_method'] !== 'cash') {
                throw new ApiException('Ръчната сверка поддържа POS или плащане в брой.', 409);
            }
            completeApprovedPayment($pdo, $payment, $order, (int)$staff['id'], $transactionRef !== '' ? $transactionRef : null, true);
        } else {
            if ($order['channel'] === 'desk') {
                releaseDeskCheckoutReservation($pdo, (int)$order['id'], (string)$order['order_number']);
                allocateFifoReservations($pdo);
            }
            $declineMessage = $payment['payment_method'] === 'cash'
                ? 'Администраторът потвърди, че плащане в брой не е получено.'
                : 'Администраторът потвърди, че терминалът не е одобрил плащането.';
            $update = $pdo->prepare("
                UPDATE payments
                SET status = 'declined',
                    error_code = 'MANUALLY_RECONCILED_DECLINED',
                    error_message = :error_message,
                    resolved_by = :staff_id,
                    resolution_note = :note,
                    updated_at = NOW(), completed_at = NOW()
                WHERE id = :id AND status IN ('unknown', 'processing')
            ");
            $update->execute([
                ':error_message' => $declineMessage,
                ':staff_id' => (int)$staff['id'],
                ':note' => $note,
                ':id' => $paymentId,
            ]);
            if ($update->rowCount() !== 1) throw new ApiException('Платежният опит вече е променен.', 409);
        }

        if ($decision === 'approved' && $note !== '') {
            $noteStmt = $pdo->prepare('UPDATE payments SET resolution_note = :note WHERE id = :id');
            $noteStmt->execute([':note' => $note, ':id' => $paymentId]);
        }
        $pdo->commit();
        return getOrderApiState($pdo, (int)$payment['order_id']);
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function cancelOrder(PDO $pdo, array $input): array
{
    $orderId = validateInteger($input['order_id'] ?? null, 'Поръчка', 1, PHP_INT_MAX);
    $pdo->beginTransaction();
    try {
        lockInventory($pdo);
        $select = $pdo->prepare('SELECT id, order_number, status, channel FROM orders WHERE id = :id FOR UPDATE');
        $select->execute([':id' => $orderId]);
        $order = $select->fetch();
        if (!$order) throw new ApiException('Поръчката не е намерена.', 404);
        if ($order['status'] !== 'pending') {
            throw new ApiException('Само чакащи (pending) поръчки могат да бъдат отказани.', 409);
        }
        $activePayment = $pdo->prepare("SELECT id, status FROM payments WHERE order_id = :order_id AND status IN ('initiated', 'processing', 'unknown') ORDER BY id DESC LIMIT 1 FOR UPDATE");
        $activePayment->execute([':order_id' => $orderId]);
        $activePaymentRow = $activePayment->fetch();
        if ($activePaymentRow) {
            throw new ApiException('Поръчката има плащане с незавършен или неясен резултат. Първо трябва да бъде проверен терминалът.', 409, [
                'payment_id' => (int)$activePaymentRow['id'],
                'payment_status' => $activePaymentRow['status'],
            ]);
        }

        $itemsStmt = $pdo->prepare('SELECT variant_id, quantity, reserved_quantity FROM order_items WHERE order_id = :order_id ORDER BY variant_id FOR UPDATE');
        $itemsStmt->execute([':order_id' => $orderId]);
        $items = $itemsStmt->fetchAll();

        $releaseVariant = $pdo->prepare('UPDATE product_variants SET reserved_qty = reserved_qty - :quantity_subtract, updated_at = NOW() WHERE id = :variant_id AND reserved_qty >= :quantity_check');
        $releaseMovement = $pdo->prepare("
            INSERT INTO stock_movements (variant_id, delta_qty, reserved_delta_qty, reason, reference_id, stock_model_version)
            VALUES (:variant_id, 0, :reserved_delta, 'order_cancelled', :reference, 1)
        ");

        foreach ($items as $item) {
            $variantId = (int)$item['variant_id'];
            $reserved = (int)$item['reserved_quantity'];
            if ($reserved <= 0) continue;
            $releaseVariant->execute([':quantity_subtract' => $reserved, ':quantity_check' => $reserved, ':variant_id' => $variantId]);
            if ($releaseVariant->rowCount() !== 1) throw new ApiException('Неуспешно освобождаване на резервирана наличност.', 409);
            $releaseMovement->execute([
                ':variant_id' => $variantId,
                ':reserved_delta' => -$reserved,
                ':reference' => (string)$order['order_number'],
            ]);
        }

        $updateOrder = $pdo->prepare("UPDATE orders SET status = 'cancelled' WHERE id = :id");
        $updateOrder->execute([':id' => $orderId]);
        enqueueOrderNotification($pdo, $orderId, 'cancelled');
        $pdo->prepare('UPDATE order_items SET reserved_quantity = 0 WHERE order_id = :order_id AND reserved_quantity > 0')
            ->execute([':order_id' => $orderId]);

        $allocation = allocateFifoReservations($pdo);
        $pdo->commit();

        return [
            'id' => $orderId,
            'order_number' => $order['order_number'],
            'status' => 'cancelled',
            'released_items' => count($items),
            'fifo_allocated_quantity' => (int)$allocation['allocated_quantity'],
        ];
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}



/** Stage 5 reporting and server-side list helpers. */
function queryInt(string $key, int $default, int $min, int $max): int
{
    $raw = $_GET[$key] ?? $default;
    $value = filter_var($raw, FILTER_VALIDATE_INT);
    if ($value === false || $value < $min || $value > $max) {
        throw new ApiException("Невалидна стойност за параметъра „{$key}“.", 422);
    }
    return (int)$value;
}

function queryText(string $key, int $maxLength = 120): string
{
    return validateText($_GET[$key] ?? '', $key, $maxLength, false);
}

function queryDate(string $key): ?string
{
    $value = trim((string)($_GET[$key] ?? ''));
    if ($value === '') return null;
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    $errors = DateTimeImmutable::getLastErrors();
    if (!$date || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) || $date->format('Y-m-d') !== $value) {
        throw new ApiException("Невалидна дата за „{$key}“ (очаква се YYYY-MM-DD).", 422);
    }
    return $value;
}

function queryDateRange(string $fromKey = 'date_from', string $toKey = 'date_to'): array
{
    $from = queryDate($fromKey);
    $to = queryDate($toKey);
    if ($from !== null && $to !== null && $from > $to) {
        throw new ApiException('Началната дата не може да е след крайната дата.', 422);
    }
    if ($from !== null && $to !== null) {
        $fromDate = new DateTimeImmutable($from);
        $toDate = new DateTimeImmutable($to);
        if ($fromDate->diff($toDate)->days > 365) {
            throw new ApiException('Периодът не може да надвишава 366 календарни дни.', 422);
        }
    }
    return [$from, $to];
}

function getAuditLogPage(PDO $pdo): array
{
    $page = queryInt('page', 1, 1, 1000000);
    $perPage = queryInt('per_page', 25, 10, 100);
    $search = queryText('q', 120);
    $event = queryText('event', 80);
    [$from, $to] = queryDateRange();
    $where = [];
    $params = [];
    if ($search !== '') {
        $where[] = "CONCAT_WS(' ', COALESCE(actor_username,''), summary, COALESCE(entity_id,''), event_key) ILIKE :q";
        $params[':q'] = '%' . $search . '%';
    }
    if ($event !== '') {
        $where[] = 'event_key ILIKE :event';
        $params[':event'] = '%' . $event . '%';
    }
    addDateRangeWhere($where, $params, 'created_at', $from, $to, 'audit');
    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
    $count = $pdo->prepare("SELECT COUNT(*) FROM audit_log {$whereSql}");
    $count->execute($params);
    $total = (int)$count->fetchColumn();
    $meta = pageEnvelope($page, $perPage, $total);
    $page = min($page, $meta['total_pages']);
    $offset = ($page - 1) * $perPage;
    $stmt = $pdo->prepare(<<<SQL
        SELECT id, actor_username, actor_role, actor_type, event_key,
               entity_type, entity_id, summary, details, request_id, created_at
        FROM audit_log
        {$whereSql}
        ORDER BY id DESC
        LIMIT :limit OFFSET :offset
SQL
    );
    foreach ($params as $key => $value) $stmt->bindValue($key, $value);
    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $rows = array_map(static function (array $row): array {
        $details = is_array($row['details']) ? $row['details'] : json_decode((string)$row['details'], true);
        return [
            'id' => (int)$row['id'],
            'actor_username' => $row['actor_username'],
            'actor_role' => $row['actor_role'],
            'actor_type' => $row['actor_type'],
            'event_key' => $row['event_key'],
            'entity_type' => $row['entity_type'],
            'entity_id' => $row['entity_id'],
            'summary' => $row['summary'],
            'details' => is_array($details) ? $details : [],
            'request_id' => $row['request_id'],
            'created_at' => $row['created_at'],
        ];
    }, $stmt->fetchAll());
    return ['audit' => $rows] + pageEnvelope($page, $perPage, $total);
}

function appTimezoneName(): string
{
    $name = trim((string)(getenv('APP_TIMEZONE') ?: 'Europe/Sofia'));
    try {
        new DateTimeZone($name);
    } catch (Throwable) {
        throw new ApiException('Невалидна APP_TIMEZONE конфигурация. Използвай IANA име, например Europe/Sofia.', 500);
    }
    return $name;
}

function addDateRangeWhere(array &$where, array &$params, string $column, ?string $from, ?string $to, string $prefix): void
{
    $timezone = appTimezoneName();
    if ($from !== null) {
        $where[] = "{$column} >= (CAST(:{$prefix}_from AS DATE)::timestamp AT TIME ZONE :{$prefix}_from_tz)";
        $params[":{$prefix}_from"] = $from;
        $params[":{$prefix}_from_tz"] = $timezone;
    }
    if ($to !== null) {
        $where[] = "{$column} < ((CAST(:{$prefix}_to AS DATE) + INTERVAL '1 day') AT TIME ZONE :{$prefix}_to_tz)";
        $params[":{$prefix}_to"] = $to;
        $params[":{$prefix}_to_tz"] = $timezone;
    }
}

function pageEnvelope(int $page, int $perPage, int $total): array
{
    return [
        'page' => $page,
        'per_page' => $perPage,
        'total' => $total,
        'total_pages' => max(1, (int)ceil($total / max(1, $perPage))),
    ];
}

function attachOrderItemsAndLatestPayment(PDO $pdo, array $rows): array
{
    if ($rows === []) return [];
    $ids = array_map(static fn(array $row): int => (int)$row['id'], $rows);
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $orders = [];
    foreach ($rows as $row) {
        $id = (int)$row['id'];
        $orders[$id] = [
            'id' => $id,
            'order_number' => $row['order_number'],
            'channel' => $row['channel'],
            'status' => $row['status'],
            'customer_name' => $row['customer_name'],
            'customer_contact' => $row['customer_contact'],
            'payment_method' => $row['payment_method'],
            'pos_tx_ref' => $row['pos_tx_ref'],
            'pickup_code' => $row['pickup_code'] ?? null,
            'customer_email' => $row['customer_email'] ?? null,
            'total_eur' => (float)$row['total_eur'],
            'created_at' => $row['created_at'],
            'ready_for_pickup' => false,
            'backordered_quantity' => 0,
            'latest_payment' => null,
            'items' => [],
        ];
    }

    $itemStmt = $pdo->prepare("
        SELECT oi.id, oi.order_id, oi.variant_id, oi.quantity, oi.reserved_quantity,
               oi.unit_price_eur, (oi.quantity - oi.reserved_quantity) AS backordered_quantity,
               COALESCE(oi.sku_snapshot, v.sku) AS sku,
               COALESCE(oi.variant_label_snapshot, v.label) AS variant_label,
               COALESCE(oi.product_name_snapshot, p.name) AS product_name,
               COALESCE((
                   SELECT pi.image_url
                   FROM product_images pi
                   WHERE pi.product_id = p.id
                   ORDER BY pi.is_primary DESC, pi.sort_order ASC, pi.id ASC
                   LIMIT 1
               ), p.image_url) AS product_image_url
        FROM order_items oi
        JOIN product_variants v ON v.id = oi.variant_id
        JOIN products p ON p.id = v.product_id
        WHERE oi.order_id IN ({$placeholders})
        ORDER BY oi.id ASC
    ");
    $itemStmt->execute($ids);
    foreach ($itemStmt->fetchAll() as $item) {
        $orderId = (int)$item['order_id'];
        if (!isset($orders[$orderId])) continue;
        $orders[$orderId]['items'][] = [
            'id' => (int)$item['id'],
            'variant_id' => (int)$item['variant_id'],
            'product_name' => $item['product_name'],
            'variant_label' => $item['variant_label'],
            'sku' => $item['sku'],
            'image_url' => $item['product_image_url'] !== null ? (string)$item['product_image_url'] : null,
            'quantity' => (int)$item['quantity'],
            'reserved_quantity' => (int)$item['reserved_quantity'],
            'backordered_quantity' => (int)$item['backordered_quantity'],
            'unit_price_eur' => (float)$item['unit_price_eur'],
        ];
        $orders[$orderId]['backordered_quantity'] += (int)$item['backordered_quantity'];
    }

    foreach ($orders as $id => $order) {
        if ($order['status'] === 'pending' && $order['channel'] === 'preorder') {
            $orders[$id]['ready_for_pickup'] = $order['items'] !== [] && $order['backordered_quantity'] === 0;
        } elseif ($order['status'] === 'pending' && $order['channel'] === 'desk') {
            $orders[$id]['ready_for_pickup'] = true;
        }
    }

    $paymentStmt = $pdo->prepare("
        SELECT DISTINCT ON (p.order_id)
            p.order_id, p.id, p.payment_method, p.provider, p.status,
            p.transaction_ref, p.error_code, p.error_message, p.fiscal_print_result,
            p.receipt_number, p.invoice_number, p.z_number, p.receipt_date, p.fiscal_warning
        FROM payments p
        WHERE p.order_id IN ({$placeholders})
        ORDER BY p.order_id, p.id DESC
    ");
    $paymentStmt->execute($ids);
    foreach ($paymentStmt->fetchAll() as $payment) {
        $orderId = (int)$payment['order_id'];
        if (!isset($orders[$orderId])) continue;
        $orders[$orderId]['latest_payment'] = [
            'id' => (int)$payment['id'],
            'payment_method' => $payment['payment_method'],
            'provider' => $payment['provider'],
            'status' => $payment['status'],
            'transaction_ref' => $payment['transaction_ref'],
            'error_code' => $payment['error_code'],
            'error_message' => $payment['error_message'],
            'fiscal_print_result' => $payment['fiscal_print_result'],
            'receipt_number' => $payment['receipt_number'] !== null ? (int)$payment['receipt_number'] : null,
            'invoice_number' => $payment['invoice_number'] !== null ? (int)$payment['invoice_number'] : null,
            'z_number' => $payment['z_number'] !== null ? (int)$payment['z_number'] : null,
            'receipt_date' => $payment['receipt_date'],
            'fiscal_warning' => $payment['fiscal_warning'],
        ];
    }
    return array_values($orders);
}

function getStaffOrdersPage(PDO $pdo): array
{
    $page = queryInt('page', 1, 1, 1000000);
    $perPage = queryInt('per_page', 20, 10, 100);
    $search = queryText('q', 120);
    $channel = queryText('channel', 20);
    $status = queryText('status', 20);
    $payment = queryText('payment', 32);
    $readiness = queryText('readiness', 20);
    [$from, $to] = queryDateRange();

    if ($channel !== '' && !in_array($channel, ['preorder', 'desk'], true)) throw new ApiException('Невалиден канал.', 422);
    if ($status !== '' && !in_array($status, ['pending', 'paid', 'cancelled'], true)) throw new ApiException('Невалиден статус.', 422);
    if ($payment !== '' && !in_array($payment, ['pay_later', 'cash', 'pos_terminal'], true)) throw new ApiException('Невалиден метод на плащане.', 422);
    if ($readiness !== '' && !in_array($readiness, ['ready', 'waiting'], true)) throw new ApiException('Невалиден филтър за готовност.', 422);

    $where = ['1=1'];
    $params = [];
    if ($channel !== '') { $where[] = 'o.channel = :channel'; $params[':channel'] = $channel; }
    if ($status !== '') { $where[] = 'o.status = :status'; $params[':status'] = $status; }
    if ($payment !== '') { $where[] = 'o.payment_method = :payment'; $params[':payment'] = $payment; }
    addDateRangeWhere($where, $params, 'o.created_at', $from, $to, 'orders');
    if ($readiness === 'ready') {
        $where[] = "o.channel = 'preorder' AND o.status = 'pending' AND EXISTS (SELECT 1 FROM order_items r WHERE r.order_id=o.id) AND NOT EXISTS (SELECT 1 FROM order_items r WHERE r.order_id=o.id AND r.reserved_quantity < r.quantity)";
    } elseif ($readiness === 'waiting') {
        $where[] = "o.channel = 'preorder' AND o.status = 'pending' AND EXISTS (SELECT 1 FROM order_items r WHERE r.order_id=o.id AND r.reserved_quantity < r.quantity)";
    }
    if ($search !== '') {
        $where[] = "(
            POSITION(LOWER(:q1) IN LOWER(COALESCE(o.order_number,''))) > 0 OR
            POSITION(LOWER(:q2) IN LOWER(COALESCE(o.customer_name,''))) > 0 OR
            POSITION(LOWER(:q3) IN LOWER(COALESCE(o.customer_contact,''))) > 0 OR
            POSITION(LOWER(:q4) IN LOWER(COALESCE(o.pos_tx_ref,''))) > 0 OR
            POSITION(LOWER(:q5) IN LOWER(COALESCE(o.payment_method,''))) > 0 OR
            POSITION(LOWER(:q10) IN LOWER(COALESCE(o.pickup_code,''))) > 0 OR
            POSITION(LOWER(:q11) IN LOWER(COALESCE(o.customer_email,''))) > 0 OR
            EXISTS (
                SELECT 1 FROM order_items si
                JOIN product_variants sv ON sv.id=si.variant_id
                JOIN products sp ON sp.id=sv.product_id
                WHERE si.order_id=o.id AND (
                    POSITION(LOWER(:q6) IN LOWER(COALESCE(si.product_name_snapshot,sp.name,''))) > 0 OR
                    POSITION(LOWER(:q7) IN LOWER(COALESCE(si.variant_label_snapshot,sv.label,''))) > 0 OR
                    POSITION(LOWER(:q8) IN LOWER(COALESCE(si.sku_snapshot,sv.sku,''))) > 0
                )
            ) OR EXISTS (
                SELECT 1 FROM payments pp WHERE pp.order_id=o.id AND
                POSITION(LOWER(:q9) IN LOWER(COALESCE(pp.transaction_ref,''))) > 0
            )
        )";
        for ($i = 1; $i <= 11; $i++) $params[":q{$i}"] = $search;
    }
    $whereSql = implode(' AND ', $where);
    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM orders o WHERE {$whereSql}");
    $countStmt->execute($params);
    $total = (int)$countStmt->fetchColumn();
    $page = min($page, max(1, (int)ceil($total / $perPage)));
    $offset = ($page - 1) * $perPage;
    $listStmt = $pdo->prepare("
        SELECT o.id, o.order_number, o.channel, o.status, o.customer_name, o.customer_contact, o.customer_email,
               o.payment_method, o.pos_tx_ref, o.pickup_code, o.total_eur, o.created_at
        FROM orders o
        WHERE {$whereSql}
        ORDER BY o.id DESC
        LIMIT :limit_rows OFFSET :offset_rows
    ");
    foreach ($params as $key => $value) $listStmt->bindValue($key, $value);
    $listStmt->bindValue(':limit_rows', $perPage, PDO::PARAM_INT);
    $listStmt->bindValue(':offset_rows', $offset, PDO::PARAM_INT);
    $listStmt->execute();
    $rows = $listStmt->fetchAll();
    return pageEnvelope($page, $perPage, $total) + [
        'orders' => attachOrderItemsAndLatestPayment($pdo, $rows),
    ];
}

function getOrderDetail(PDO $pdo): array
{
    $orderId = queryInt('order_id', 0, 1, PHP_INT_MAX);
    $stmt = $pdo->prepare("SELECT id, order_number, channel, status, customer_name, customer_contact, customer_email, payment_method, pos_tx_ref, pickup_code, total_eur, created_at FROM orders WHERE id=:id");
    $stmt->execute([':id' => $orderId]);
    $order = $stmt->fetch();
    if (!$order) throw new ApiException('Поръчката не е намерена.', 404);
    $orders = attachOrderItemsAndLatestPayment($pdo, [$order]);
    $items = $orders[0]['items'] ?? [];
    $paymentsStmt = $pdo->prepare("
        SELECT id, payment_method, provider, status, amount_eur, currency,
               transaction_ref, provider_payment_id, error_code, error_message,
               fiscal_print_result, receipt_number, invoice_number, z_number,
               receipt_date, fiscal_warning, resolution_note, created_at,
               updated_at, completed_at
        FROM payments WHERE order_id=:order_id ORDER BY id DESC
    ");
    $paymentsStmt->execute([':order_id' => $orderId]);
    $payments = array_map(static function (array $p): array {
        return [
            'id' => (int)$p['id'], 'payment_method' => $p['payment_method'],
            'provider' => $p['provider'], 'status' => $p['status'],
            'amount_eur' => (float)$p['amount_eur'], 'currency' => trim((string)$p['currency']),
            'transaction_ref' => $p['transaction_ref'], 'provider_payment_id' => $p['provider_payment_id'],
            'error_code' => $p['error_code'], 'error_message' => $p['error_message'],
            'fiscal_print_result' => $p['fiscal_print_result'],
            'receipt_number' => $p['receipt_number'] !== null ? (int)$p['receipt_number'] : null,
            'invoice_number' => $p['invoice_number'] !== null ? (int)$p['invoice_number'] : null,
            'z_number' => $p['z_number'] !== null ? (int)$p['z_number'] : null,
            'receipt_date' => $p['receipt_date'], 'fiscal_warning' => $p['fiscal_warning'],
            'resolution_note' => $p['resolution_note'], 'created_at' => $p['created_at'],
            'updated_at' => $p['updated_at'], 'completed_at' => $p['completed_at'],
        ];
    }, $paymentsStmt->fetchAll());
    $orders[0]['items'] = $items;
    return ['order' => $orders[0], 'payments' => $payments];
}

function getStaffPaymentsPage(PDO $pdo): array
{
    $page = queryInt('page', 1, 1, 1000000);
    $perPage = queryInt('per_page', 20, 10, 100);
    $search = queryText('q', 120);
    $status = queryText('status', 20);
    $method = queryText('method', 32);
    [$from, $to] = queryDateRange();
    if ($status !== '' && !in_array($status, ['initiated','processing','approved','declined','unknown','failed'], true)) throw new ApiException('Невалиден платежен статус.', 422);
    if ($method !== '' && !in_array($method, ['cash','pos_terminal'], true)) throw new ApiException('Невалиден метод на плащане.', 422);
    $where = ['1=1']; $params = [];
    if ($status !== '') { $where[] = 'p.status=:status'; $params[':status'] = $status; }
    if ($method !== '') { $where[] = 'p.payment_method=:method'; $params[':method'] = $method; }
    addDateRangeWhere($where, $params, 'p.created_at', $from, $to, 'payments');
    if ($search !== '') {
        $where[] = "(POSITION(LOWER(:pq1) IN LOWER(COALESCE(o.order_number,'')))>0 OR POSITION(LOWER(:pq2) IN LOWER(COALESCE(p.transaction_ref,'')))>0 OR POSITION(LOWER(:pq3) IN LOWER(COALESCE(p.error_message,'')))>0 OR POSITION(LOWER(:pq4) IN LOWER(COALESCE(p.error_code,'')))>0 OR POSITION(LOWER(:pq5) IN LOWER(COALESCE(p.provider,'')))>0)";
        for ($i=1;$i<=5;$i++) $params[":pq{$i}"]=$search;
    }
    $whereSql=implode(' AND ',$where);
    $count=$pdo->prepare("SELECT COUNT(*) FROM payments p JOIN orders o ON o.id=p.order_id WHERE {$whereSql}");
    $count->execute($params); $total=(int)$count->fetchColumn();
    $page=min($page,max(1,(int)ceil($total/$perPage)));
    $offset=($page-1)*$perPage;
    $stmt=$pdo->prepare("
        SELECT p.id,p.order_id,o.order_number,o.channel AS order_channel,p.payment_method,p.provider,p.status,p.amount_eur,p.currency,
               p.transaction_ref,p.provider_payment_id,p.error_code,p.error_message,p.fiscal_print_result,p.receipt_number,p.invoice_number,p.z_number,
               p.receipt_date,p.fiscal_warning,p.resolution_note,p.created_at,p.updated_at,p.completed_at,p.created_by,creator.username AS created_by_username,
               p.resolved_by,resolver.username AS resolved_by_username
        FROM payments p JOIN orders o ON o.id=p.order_id
        LEFT JOIN staff_users creator ON creator.id=p.created_by
        LEFT JOIN staff_users resolver ON resolver.id=p.resolved_by
        WHERE {$whereSql} ORDER BY p.id DESC LIMIT :limit_rows OFFSET :offset_rows
    ");
    foreach($params as $key=>$value)$stmt->bindValue($key,$value);
    $stmt->bindValue(':limit_rows',$perPage,PDO::PARAM_INT); $stmt->bindValue(':offset_rows',$offset,PDO::PARAM_INT); $stmt->execute();
    $payments=array_map(static function(array $p):array{return [
        'id'=>(int)$p['id'],'order_id'=>(int)$p['order_id'],'order_number'=>$p['order_number'],'order_channel'=>$p['order_channel'],
        'payment_method'=>$p['payment_method'],'provider'=>$p['provider'],'status'=>$p['status'],'amount_eur'=>(float)$p['amount_eur'],
        'currency'=>trim((string)$p['currency']),'transaction_ref'=>$p['transaction_ref'],'provider_payment_id'=>$p['provider_payment_id'],
        'error_code'=>$p['error_code'],'error_message'=>$p['error_message'],'fiscal_print_result'=>$p['fiscal_print_result'],
        'receipt_number'=>$p['receipt_number']!==null?(int)$p['receipt_number']:null,'invoice_number'=>$p['invoice_number']!==null?(int)$p['invoice_number']:null,
        'z_number'=>$p['z_number']!==null?(int)$p['z_number']:null,'receipt_date'=>$p['receipt_date'],'fiscal_warning'=>$p['fiscal_warning'],
        'resolution_note'=>$p['resolution_note'],'created_at'=>$p['created_at'],'updated_at'=>$p['updated_at'],'completed_at'=>$p['completed_at'],
        'created_by_username'=>$p['created_by_username'],'resolved_by_username'=>$p['resolved_by_username'],
    ];},$stmt->fetchAll());
    return pageEnvelope($page,$perPage,$total)+['payments'=>$payments];
}

function getStaffMovementsPage(PDO $pdo): array
{
    $page=queryInt('page',1,1,1000000); $perPage=queryInt('per_page',20,10,100); $search=queryText('q',120);
    [$from,$to]=queryDateRange(); $where=['1=1']; $params=[];
    addDateRangeWhere($where,$params,'sm.created_at',$from,$to,'movements');
    if($search!==''){
        $where[]="(POSITION(LOWER(:mq1) IN LOWER(COALESCE(p.name,'')))>0 OR POSITION(LOWER(:mq2) IN LOWER(COALESCE(v.label,'')))>0 OR POSITION(LOWER(:mq3) IN LOWER(COALESCE(v.sku,'')))>0 OR POSITION(LOWER(:mq4) IN LOWER(COALESCE(sm.reason,'')))>0 OR POSITION(LOWER(:mq5) IN LOWER(COALESCE(sm.reference_id,'')))>0)";
        for($i=1;$i<=5;$i++)$params[":mq{$i}"]=$search;
    }
    $whereSql=implode(' AND ',$where);
    $count=$pdo->prepare("SELECT COUNT(*) FROM stock_movements sm JOIN product_variants v ON v.id=sm.variant_id JOIN products p ON p.id=v.product_id WHERE {$whereSql}");
    $count->execute($params);$total=(int)$count->fetchColumn();$page=min($page,max(1,(int)ceil($total/$perPage)));$offset=($page-1)*$perPage;
    $stmt=$pdo->prepare("SELECT sm.id,sm.variant_id,sm.delta_qty,sm.reserved_delta_qty,sm.stock_model_version,sm.reason,sm.reference_id,sm.created_at,v.sku,v.label AS variant_label,p.name AS product_name FROM stock_movements sm JOIN product_variants v ON v.id=sm.variant_id JOIN products p ON p.id=v.product_id WHERE {$whereSql} ORDER BY sm.id DESC LIMIT :limit_rows OFFSET :offset_rows");
    foreach($params as $key=>$value)$stmt->bindValue($key,$value);$stmt->bindValue(':limit_rows',$perPage,PDO::PARAM_INT);$stmt->bindValue(':offset_rows',$offset,PDO::PARAM_INT);$stmt->execute();
    $movements=array_map(static fn(array $m):array=>[
        'id'=>(int)$m['id'],'variant_id'=>(int)$m['variant_id'],'product_name'=>$m['product_name'],'variant_label'=>$m['variant_label'],'sku'=>$m['sku'],
        'delta_qty'=>(int)$m['delta_qty'],'reserved_delta_qty'=>(int)$m['reserved_delta_qty'],'stock_model_version'=>(int)$m['stock_model_version'],
        'reason'=>$m['reason'],'reference_id'=>$m['reference_id'],'created_at'=>$m['created_at'],
    ],$stmt->fetchAll());
    return pageEnvelope($page,$perPage,$total)+['movements'=>$movements];
}

function getReportSummary(PDO $pdo): array
{
    [$from, $to] = queryDateRange('date_from', 'date_to');
    if ($from === null || $to === null) {
        throw new ApiException('Избери начална и крайна дата за справката.', 422);
    }

    $timezone = appTimezoneName();
    $paymentStmt = $pdo->prepare("
        SELECT
          COALESCE(SUM(p.amount_eur),0) AS paid_total_eur,
          COALESCE(SUM(p.amount_eur) FILTER(WHERE p.payment_method='cash'),0) AS cash_paid_eur,
          COALESCE(SUM(p.amount_eur) FILTER(WHERE p.payment_method='pos_terminal'),0) AS pos_paid_eur,
          COALESCE(SUM(p.amount_eur) FILTER(WHERE o.channel='desk'),0) AS desk_paid_eur,
          COALESCE(SUM(p.amount_eur) FILTER(WHERE o.channel='preorder'),0) AS preorder_paid_eur,
          COUNT(DISTINCT o.id) AS paid_orders
        FROM payments p JOIN orders o ON o.id=p.order_id
        WHERE p.status='approved'
          AND p.completed_at >= (CAST(:paid_from AS DATE)::timestamp AT TIME ZONE :paid_from_tz)
          AND p.completed_at < ((CAST(:paid_to AS DATE) + INTERVAL '1 day') AT TIME ZONE :paid_to_tz)
    ");
    $paymentStmt->execute([
        ':paid_from' => $from, ':paid_from_tz' => $timezone,
        ':paid_to' => $to, ':paid_to_tz' => $timezone,
    ]);
    $paid = $paymentStmt->fetch() ?: [];

    $orderStmt = $pdo->prepare("
        SELECT COUNT(*) AS total_orders,
          COUNT(*) FILTER(WHERE status='pending') AS pending_count,
          COUNT(*) FILTER(WHERE status='cancelled') AS cancelled_count,
          COALESCE(SUM(total_eur) FILTER(WHERE status='pending'),0) AS pending_total_eur
        FROM orders
        WHERE created_at >= (CAST(:orders_from AS DATE)::timestamp AT TIME ZONE :orders_from_tz)
          AND created_at < ((CAST(:orders_to AS DATE) + INTERVAL '1 day') AT TIME ZONE :orders_to_tz)
    ");
    $orderStmt->execute([
        ':orders_from' => $from, ':orders_from_tz' => $timezone,
        ':orders_to' => $to, ':orders_to_tz' => $timezone,
    ]);
    $orders = $orderStmt->fetch() ?: [];

    $dailyStmt = $pdo->prepare("
        SELECT (p.completed_at AT TIME ZONE :daily_timezone)::date AS day,
               COALESCE(SUM(p.amount_eur),0) AS revenue,
               COUNT(DISTINCT p.order_id) AS orders
        FROM payments p
        WHERE p.status='approved'
          AND p.completed_at >= (CAST(:daily_from AS DATE)::timestamp AT TIME ZONE :daily_from_tz)
          AND p.completed_at < ((CAST(:daily_to AS DATE) + INTERVAL '1 day') AT TIME ZONE :daily_to_tz)
        GROUP BY day ORDER BY day ASC
    ");
    $dailyStmt->execute([
        ':daily_timezone' => $timezone,
        ':daily_from' => $from, ':daily_from_tz' => $timezone,
        ':daily_to' => $to, ':daily_to_tz' => $timezone,
    ]);
    $daily = array_map(static fn(array $row): array => [
        'day' => (string)$row['day'],
        'revenue' => (float)$row['revenue'],
        'orders' => (int)$row['orders'],
    ], $dailyStmt->fetchAll());

    $topStmt = $pdo->prepare("
        SELECT COALESCE(oi.product_name_snapshot,p.name) AS product_name,
               COALESCE(oi.variant_label_snapshot,v.label) AS variant_label,
               COALESCE(oi.sku_snapshot,v.sku) AS sku,
               SUM(oi.quantity)::BIGINT AS quantity,
               COALESCE(SUM(oi.quantity * oi.unit_price_eur),0) AS revenue
        FROM payments pm
        JOIN orders o ON o.id=pm.order_id
        JOIN order_items oi ON oi.order_id=o.id
        JOIN product_variants v ON v.id=oi.variant_id
        JOIN products p ON p.id=v.product_id
        WHERE pm.status='approved'
          AND pm.completed_at >= (CAST(:top_from AS DATE)::timestamp AT TIME ZONE :top_from_tz)
          AND pm.completed_at < ((CAST(:top_to AS DATE) + INTERVAL '1 day') AT TIME ZONE :top_to_tz)
        GROUP BY COALESCE(oi.product_name_snapshot,p.name),
                 COALESCE(oi.variant_label_snapshot,v.label),
                 COALESCE(oi.sku_snapshot,v.sku)
        ORDER BY quantity DESC, revenue DESC LIMIT 10
    ");
    $topStmt->execute([
        ':top_from' => $from, ':top_from_tz' => $timezone,
        ':top_to' => $to, ':top_to_tz' => $timezone,
    ]);
    $top = array_map(static fn(array $row): array => [
        'product_name' => $row['product_name'],
        'variant_label' => $row['variant_label'],
        'sku' => $row['sku'],
        'quantity' => (int)$row['quantity'],
        'revenue' => (float)$row['revenue'],
    ], $topStmt->fetchAll());

    return [
        'date_from' => $from,
        'date_to' => $to,
        'timezone' => $timezone,
        'summary' => [
            'paidTotalEur' => (float)$paid['paid_total_eur'],
            'cashPaidEur' => (float)$paid['cash_paid_eur'],
            'posPaidEur' => (float)$paid['pos_paid_eur'],
            'deskPaidEur' => (float)$paid['desk_paid_eur'],
            'preorderPaidEur' => (float)$paid['preorder_paid_eur'],
            'paidOrders' => (int)$paid['paid_orders'],
            'totalOrders' => (int)$orders['total_orders'],
            'pendingCount' => (int)$orders['pending_count'],
            'cancelledCount' => (int)$orders['cancelled_count'],
            'pendingTotalEur' => (float)$orders['pending_total_eur'],
        ],
        'daily' => $daily,
        'top_products' => $top,
        'report_basis' => 'Платеният оборот е по дата на одобрено плащане; броят и текущите статуси на поръчките са за поръчки, създадени в периода. Датите са в часовата зона ' . $timezone . '. При исторически legacy плащания датата е приблизителна и наследява датата на създаване на поръчката.',
    ];
}

function getStaffContext(PDO $pdo, array $staff): array
{
    $isAdmin = (string)($staff['role'] ?? '') === 'admin';
    $settings = $pdo->query('SELECT preorder_active, storefront_enabled, show_variant_barcodes, order_notification_email FROM store_settings WHERE id = 1')->fetch();
    $products = getPublicProducts($pdo, true);

    if (!$isAdmin) {
        // Cashier's Desk needs free-to-sell quantities, not the detailed stock ledger.
        foreach ($products as &$product) {
            foreach ($product['variants'] as &$variant) {
                unset($variant['on_hand_qty'], $variant['reserved_qty'], $variant['backordered_qty']);
            }
            unset($variant);
        }
        unset($product);
    }

    $context = [
        'version' => APP_VERSION,
        'preorder_active' => pgBool($settings['preorder_active'] ?? false),
        'storefront_enabled' => pgBool($settings['storefront_enabled'] ?? true),
        'show_variant_barcodes' => pgBool($settings['show_variant_barcodes'] ?? true),
        'products' => $products,
    ];
    if ($isAdmin) {
        $context['order_notification_email'] = (string)($settings['order_notification_email'] ?? '');
        $context['mail_enabled'] = mailEnabled();
    }

    // Financial totals are not fetched or returned for cashiers.
    if ($isAdmin) {
        $summaryRow = $pdo->query("
            SELECT
              COALESCE(SUM(total_eur) FILTER (WHERE status = 'paid'), 0) AS paid_total_eur,
              COALESCE(SUM(total_eur) FILTER (WHERE status = 'paid' AND payment_method = 'cash'), 0) AS cash_paid_eur,
              COALESCE(SUM(total_eur) FILTER (WHERE status = 'paid' AND payment_method = 'pos_terminal'), 0) AS pos_paid_eur,
              COALESCE(SUM(total_eur) FILTER (WHERE status = 'paid' AND channel = 'desk'), 0) AS desk_paid_eur,
              COALESCE(SUM(total_eur) FILTER (WHERE status = 'paid' AND channel = 'preorder'), 0) AS preorder_paid_eur,
              COALESCE(SUM(total_eur) FILTER (WHERE status = 'pending'), 0) AS pending_total_eur,
              COUNT(*) FILTER (WHERE status = 'paid') AS paid_count,
              COUNT(*) FILTER (WHERE status = 'pending') AS pending_count,
              COUNT(*) FILTER (WHERE status = 'cancelled') AS cancelled_count,
              COUNT(*) AS total_orders,
              COUNT(*) FILTER (WHERE status = 'pending' AND channel = 'preorder' AND EXISTS (SELECT 1 FROM order_items oi WHERE oi.order_id = orders.id) AND NOT EXISTS (SELECT 1 FROM order_items oi WHERE oi.order_id = orders.id AND oi.reserved_quantity < oi.quantity)) AS ready_pending_count,
              COUNT(*) FILTER (WHERE status = 'pending' AND channel = 'preorder' AND EXISTS (SELECT 1 FROM order_items oi WHERE oi.order_id = orders.id AND oi.reserved_quantity < oi.quantity)) AS backorder_pending_count
            FROM orders
        ")->fetch() ?: [];

        $paid = (float)$summaryRow['paid_total_eur'];
        $pending = (float)$summaryRow['pending_total_eur'];
        $context['summary'] = [
            'paidTotalEur' => $paid,
            'cashPaidEur' => (float)$summaryRow['cash_paid_eur'],
            'posPaidEur' => (float)$summaryRow['pos_paid_eur'],
            'deskPaidEur' => (float)$summaryRow['desk_paid_eur'],
            'preorderPaidEur' => (float)$summaryRow['preorder_paid_eur'],
            'activeTotalEur' => $paid + $pending,
            'pendingTotalEur' => $pending,
            'paidCount' => (int)$summaryRow['paid_count'],
            'pendingCount' => (int)$summaryRow['pending_count'],
            'readyPendingCount' => (int)$summaryRow['ready_pending_count'],
            'backorderedPendingCount' => (int)$summaryRow['backorder_pending_count'],
            'cancelledCount' => (int)$summaryRow['cancelled_count'],
            'totalOrders' => (int)$summaryRow['total_orders'],
        ];
    }

    return $context;
}


startAppSession();
$method = requestMethod();
$action = requestAction();

try {
    $pdo = db();
    $input = ($method === 'POST' && $action !== 'upload_product_image') ? requestJson() : [];

    if ($method === 'GET' && $action === 'version') {
        jsonOut(['version' => APP_VERSION]);
    }

    if ($method === 'GET' && $action === 'public_bootstrap') {
        $settings = $pdo->query('SELECT preorder_active, storefront_enabled FROM store_settings WHERE id = 1')->fetch();
        jsonOut([
            'version' => APP_VERSION,
            'preorder_active' => pgBool($settings['preorder_active'] ?? false),
            'storefront_enabled' => pgBool($settings['storefront_enabled'] ?? true),
            'products' => getPublicProducts($pdo),
        ]);
    }

    if ($method === 'GET' && $action === 'storefront_status') {
        $settings = $pdo->query('SELECT storefront_enabled FROM store_settings WHERE id = 1')->fetch();
        jsonOut(['storefront_enabled' => pgBool($settings['storefront_enabled'] ?? true)]);
    }

    if ($method === 'GET' && $action === 'auth_status') {
        $staff = refreshStaffSession();
        if ($staff) {
            $check = $pdo->prepare('SELECT id, username, role, is_active, session_version FROM staff_users WHERE id = :id');
            $check->execute([':id' => (int)$staff['id']]);
            $fresh = $check->fetch();
            if (!$fresh || !pgBool($fresh['is_active']) || (int)$fresh['session_version'] !== (int)($staff['session_version'] ?? 0)) {
                clearStaffSession();
                $staff = null;
            } else {
                $staff = ['id' => (int)$fresh['id'], 'username' => $fresh['username'], 'role' => $fresh['role'], 'session_version' => (int)$fresh['session_version']];
                $_SESSION['staff'] = $staff;
            }
        }
        jsonOut([
            'authenticated' => $staff !== null,
            'staff' => $staff,
            'csrf_token' => (string)$_SESSION['csrf_token'],
        ]);
    }

    if ($method === 'GET' && $action === 'staff_bootstrap') {
        requireStaff(['admin']);
        jsonOut(getStaffBootstrap($pdo));
    }

    if ($method === 'GET' && $action === 'staff_context') {
        $staff = requireStaff(['admin', 'cashier']);
        jsonOut(getStaffContext($pdo, $staff));
    }

    if ($method === 'GET' && $action === 'catalog_products') {
        requireStaff(['admin']);
        jsonOut(['products' => getPublicProducts($pdo, true, true)]);
    }

    if ($method === 'GET' && $action === 'staff_orders') {
        requireStaff(['admin', 'cashier']);
        jsonOut(getStaffOrdersPage($pdo));
    }

    if ($method === 'GET' && $action === 'order_detail') {
        requireStaff(['admin', 'cashier']);
        jsonOut(getOrderDetail($pdo));
    }

    if ($method === 'GET' && $action === 'staff_payments') {
        requireStaff(['admin']);
        jsonOut(getStaffPaymentsPage($pdo));
    }

    if ($method === 'GET' && $action === 'staff_movements') {
        requireStaff(['admin']);
        jsonOut(getStaffMovementsPage($pdo));
    }

    if ($method === 'GET' && $action === 'staff_users') {
        requireStaff(['admin']);
        jsonOut(getStaffUsers($pdo));
    }

    if ($method === 'GET' && $action === 'audit_log') {
        requireStaff(['admin']);
        jsonOut(getAuditLogPage($pdo));
    }

    if ($method === 'GET' && $action === 'report_summary') {
        requireStaff(['admin']);
        jsonOut(getReportSummary($pdo));
    }

    if ($method === 'POST') {
        ensureSameOriginWhenProvided();
    }

    if ($method === 'POST' && $action === 'login') {
        requireHttpsForStaff();
        requireCsrf();
        $username = validateText($input['username'] ?? '', 'Потребителско име', 80, true);
        $password = (string)($input['password'] ?? '');
        if ($password === '' || strlen($password) > 4096) {
            throw new ApiException('Невалидно потребителско име или парола.', 401);
        }

        $throttleKey = loginThrottleKey($username);
        try {
            assertLoginNotThrottled($pdo, $throttleKey);
        } catch (ApiException $error) {
            if ($error->httpStatus === 429) {
                auditEvent($pdo, null, 'anonymous', 'auth.login_throttled', 'staff_user', null, 'Блокиран опит за вход поради твърде много неуспешни опити.', [], $username);
            }
            throw $error;
        }

        $stmt = $pdo->prepare('SELECT id, username, password_hash, role, is_active, session_version FROM staff_users WHERE LOWER(BTRIM(username)) = LOWER(BTRIM(:username)) LIMIT 1');
        $stmt->execute([':username' => $username]);
        $user = $stmt->fetch();

        if (!$user || !pgBool($user['is_active']) || !password_verify($password, (string)$user['password_hash'])) {
            recordFailedLogin($pdo, $throttleKey);
            auditEvent($pdo, null, 'anonymous', 'auth.login_failed', 'staff_user', $user ? (int)$user['id'] : null, 'Неуспешен опит за служебен вход.', [], $username);
            throw new ApiException('Невалидно потребителско име или парола.', 401);
        }

        clearLoginFailures($pdo, $throttleKey);
        session_regenerate_id(true);
        $_SESSION['staff'] = [
            'id' => (int)$user['id'],
            'username' => $user['username'],
            'role' => $user['role'],
            'session_version' => (int)$user['session_version'],
        ];
        $_SESSION['staff_authenticated_at'] = time();
        $_SESSION['staff_last_activity_at'] = time();
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

        $update = $pdo->prepare('UPDATE staff_users SET last_login_at = NOW(), updated_at = NOW() WHERE id = :id');
        $update->execute([':id' => (int)$user['id']]);
        auditEvent($pdo, $_SESSION['staff'], 'staff', 'auth.login_success', 'staff_user', (int)$user['id'], 'Успешен служебен вход.');

        jsonOut([
            'authenticated' => true,
            'staff' => $_SESSION['staff'],
            'csrf_token' => (string)$_SESSION['csrf_token'],
        ]);
    }

    if ($method === 'POST' && $action === 'logout') {
        requireCsrf();
        $actor = currentStaff();
        if ($actor) auditEvent($pdo, $actor, 'staff', 'auth.logout', 'staff_user', (int)$actor['id'], 'Служителят излезе от системата.');
        clearStaffSession();
        jsonOut(['logged_out' => true, 'csrf_token' => (string)($_SESSION['csrf_token'] ?? '')]);
    }

    if ($method === 'POST' && $action === 'create_order') {
        $channel = (string)($input['channel'] ?? '');
        $staff = null;
        if ($channel === 'desk') {
            $staff = requireStaff(['admin', 'cashier']);
        } else {
            requirePublicPreorderOrigin();
        }
        $result = createOrder($pdo, $input, $staff);
        if (empty($result['duplicate_request']) && empty($result['duplicate_payment_request'])) {
            $actorType = $staff ? 'staff' : 'public';
            auditEvent($pdo, $staff, $actorType, 'order.created', 'order', (int)($result['id'] ?? 0),
                $channel === 'desk' ? 'Създадена е продажба на място.' : 'Създадена е Pre-order резервация.',
                ['channel' => $channel, 'total_eur' => (float)($result['total_eur'] ?? 0), 'status' => $result['status'] ?? 'pending']);
            if ($channel === 'desk' && isset($result['payment']) && is_array($result['payment'])) {
                auditEvent($pdo, $staff, 'staff', 'payment.completed_attempt', 'payment', (int)($result['payment']['id'] ?? 0),
                    'Завършен е опит за плащане при създаване на продажба.',
                    ['status' => $result['payment']['status'] ?? 'unknown', 'method' => $result['payment']['payment_method'] ?? ($input['payment_method'] ?? null), 'provider' => $result['payment']['provider'] ?? null, 'amount_eur' => (float)($result['total_eur'] ?? 0)]);
            }
        }
        jsonOut($result, 201);
    }

    if ($method === 'POST' && $action === 'toggle_preorder') {
        $staff = requireStaff(['admin']);
        $active = pgBool($input['preorder_active'] ?? false);
        $stmt = $pdo->prepare('UPDATE store_settings SET preorder_active = :active, updated_at = NOW() WHERE id = 1');
        $stmt->execute([':active' => $active ? 'true' : 'false']);
        auditEvent($pdo, $staff, 'staff', 'settings.preorder_toggled', 'store_settings', '1', $active ? 'Pre-order режимът е активиран.' : 'Pre-order режимът е спрян.', ['preorder_active' => $active]);
        jsonOut(['preorder_active' => $active]);
    }

    if ($method === 'POST' && $action === 'update_storefront_availability') {
        $staff = requireStaff(['admin']);
        if (!array_key_exists('storefront_enabled', $input) || !is_bool($input['storefront_enabled'])) {
            throw new ApiException('Невалидна настройка за публичния магазин.', 422);
        }
        $enabled = $input['storefront_enabled'];
        $stmt = $pdo->prepare('UPDATE store_settings SET storefront_enabled = :enabled, updated_at = NOW() WHERE id = 1 RETURNING storefront_enabled');
        $stmt->execute([':enabled' => $enabled ? 'true' : 'false']);
        $savedRow = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$savedRow || !array_key_exists('storefront_enabled', $savedRow)) {
            throw new ApiException('Настройките на магазина не са намерени.', 500);
        }
        $enabled = pgBool($savedRow['storefront_enabled']);
        auditEvent($pdo, $staff, 'staff', 'settings.storefront_availability_changed', 'store_settings', '1', $enabled ? 'Публичният магазин е активиран.' : 'Публичният магазин е спрян.', ['storefront_enabled' => $enabled]);
        jsonOut(['storefront_enabled' => $enabled]);
    }

    if ($method === 'POST' && $action === 'update_variant_barcode_visibility') {
        $staff = requireStaff(['admin']);
        if (!array_key_exists('show_variant_barcodes', $input)) {
            throw new ApiException('Липсва настройка за показване на баркодовете.', 422);
        }
        if (!is_bool($input['show_variant_barcodes'])) {
            throw new ApiException('Невалидна стойност за показване на баркодовете.', 422);
        }
        $visible = $input['show_variant_barcodes'];
        $stmt = $pdo->prepare('UPDATE store_settings SET show_variant_barcodes = :visible, updated_at = NOW() WHERE id = 1 RETURNING show_variant_barcodes');
        $stmt->execute([':visible' => $visible ? 'true' : 'false']);
        $savedRow = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$savedRow || !array_key_exists('show_variant_barcodes', $savedRow)) {
            throw new ApiException('Настройките на магазина не са намерени.', 500);
        }
        $visible = pgBool($savedRow['show_variant_barcodes']);
        auditEvent($pdo, $staff, 'staff', 'settings.variant_barcodes_visibility_changed', 'store_settings', '1', $visible ? 'Показването на баркодовете в рецепция е включено.' : 'Показването на баркодовете в рецепция е изключено.', ['show_variant_barcodes' => $visible]);
        jsonOut(['show_variant_barcodes' => $visible]);
    }

    if ($method === 'POST' && $action === 'update_order_notification_email') {
        $staff = requireStaff(['admin']);
        $email = validateOptionalEmail($input['order_notification_email'] ?? '', 'Основна поща за известия');
        $stmt = $pdo->prepare('UPDATE store_settings SET order_notification_email = :email, updated_at = NOW() WHERE id = 1');
        $stmt->execute([':email' => $email !== '' ? $email : null]);
        auditEvent($pdo, $staff, 'staff', 'settings.order_notification_email_changed', 'store_settings', '1', $email !== '' ? 'Зададена е основна поща за нови резервации.' : 'Основната поща за нови резервации е изключена.', ['enabled' => $email !== '']);
        jsonOut(['order_notification_email' => $email]);
    }

    if ($method === 'POST' && $action === 'create_product') {
        $staff = requireStaff(['admin']);
        $result = createProduct($pdo, $input);
        auditEvent($pdo, $staff, 'staff', 'catalog.product_created', 'product', (int)$result['product_id'], 'Създаден е продукт.', ['sku' => $result['sku'], 'stock_policy' => $result['preorder_stock_policy']]);
        jsonOut($result, 201);
    }

    if ($method === 'POST' && $action === 'update_product') {
        $staff = requireStaff(['admin']);
        $result = updateProduct($pdo, $input);
        auditEvent($pdo, $staff, 'staff', 'catalog.product_updated', 'product', (int)$result['product_id'], 'Редактирани са данните на продукт.', ['is_active' => $result['is_active'], 'is_featured' => $result['is_featured'], 'stock_policy' => $result['preorder_stock_policy']]);
        jsonOut($result);
    }

    if ($method === 'POST' && $action === 'update_variant') {
        $staff = requireStaff(['admin']);
        $result = updateVariant($pdo, $input);
        auditEvent($pdo, $staff, 'staff', 'catalog.variant_updated', 'variant', (int)$result['variant_id'], 'Редактирани са данните на вариант.', ['product_id' => $result['product_id'], 'sku' => $result['sku'], 'price_eur' => $result['price_eur'], 'is_active' => $result['is_active']]);
        jsonOut($result);
    }

    if ($method === 'POST' && $action === 'add_product_image') {
        $staff = requireStaff(['admin']);
        $result = addProductImageUrl($pdo, $input);
        auditEvent($pdo, $staff, 'staff', 'catalog.image_added', 'product', (int)$result['product_id'], 'Добавена е снимка към продукт.', ['image_id' => $result['id']]);
        jsonOut($result, 201);
    }

    if ($method === 'POST' && $action === 'upload_product_image') {
        $staff = requireStaff(['admin']);
        $productId = validateInteger($_POST['product_id'] ?? null, 'Продукт', 1, PHP_INT_MAX);
        $altText = validateText($_POST['alt_text'] ?? '', 'Алтернативен текст', 200);
        $file = $_FILES['image'] ?? [];
        $result = uploadProductImage($pdo, $productId, $file, $altText);
        auditEvent($pdo, $staff, 'staff', 'catalog.image_uploaded', 'product', $productId, 'Качена е продуктова снимка.', ['image_id' => $result['id']]);
        jsonOut($result, 201);
    }

    if ($method === 'POST' && $action === 'set_product_primary_image') {
        $staff = requireStaff(['admin']);
        $result = setPrimaryProductImage($pdo, $input);
        auditEvent($pdo, $staff, 'staff', 'catalog.primary_image_changed', 'product', (int)$result['product_id'], 'Променена е основната снимка на продукт.', ['image_id' => $result['image_id']]);
        jsonOut($result);
    }

    if ($method === 'POST' && $action === 'delete_product_image') {
        $staff = requireStaff(['admin']);
        $result = deleteProductImage($pdo, $input);
        auditEvent($pdo, $staff, 'staff', 'catalog.image_deleted', 'product', (int)$result['product_id'], 'Премахната е снимка от продукт.', ['image_id' => $result['image_id']]);
        jsonOut($result);
    }

    if ($method === 'POST' && $action === 'add_variant') {
        $staff = requireStaff(['admin']);
        $result = addVariant($pdo, $input);
        auditEvent($pdo, $staff, 'staff', 'catalog.variant_created', 'variant', (int)$result['variant_id'], 'Добавен е вариант към продукт.', ['product_id' => (int)$result['product_id'], 'sku' => $result['sku']]);
        jsonOut($result, 201);
    }

    if ($method === 'POST' && $action === 'set_product_stock_policy') {
        $staff = requireStaff(['admin']);
        $result = setProductStockPolicy($pdo, $input);
        auditEvent($pdo, $staff, 'staff', 'catalog.stock_policy_changed', 'product', (int)$result['product_id'], 'Променена е политиката за наличност на продукт.', ['stock_policy' => $result['preorder_stock_policy']]);
        jsonOut($result);
    }

    if ($method === 'POST' && $action === 'reallocate_fifo') {
        $staff = requireStaff(['admin']);
        $result = runFifoAllocator($pdo);
        auditEvent($pdo, $staff, 'staff', 'stock.fifo_reallocated', 'inventory', null, 'Ръчно е стартирано FIFO преразпределение по варианти.', [
            'allocated_quantity' => (int)$result['allocated_quantity'],
            'pending_lines' => (int)$result['pending_lines'],
            'pending_variants' => (int)$result['pending_variants'],
        ]);
        jsonOut($result);
    }

    if ($method === 'POST' && $action === 'adjust_stock') {
        $staff = requireStaff(['admin']);
        $result = adjustStock($pdo, $input, $staff);
        auditEvent($pdo, $staff, 'staff', 'stock.adjusted', 'variant', (int)$result['variant_id'], 'Извършена е складова корекция.', ['delta_qty' => (int)($input['delta_qty'] ?? 0), 'on_hand_qty' => $result['on_hand_qty'], 'reserved_qty' => $result['reserved_qty'], 'available_qty' => $result['available_qty'], 'allocated_quantity' => $result['allocated_quantity']]);
        jsonOut($result);
    }

    if ($method === 'POST' && $action === 'create_staff_user') {
        $staff = requireStaff(['admin']);
        $result = createStaffUser($pdo, $input);
        auditEvent($pdo, $staff, 'staff', 'staff_user.created', 'staff_user', (int)$result['id'], 'Създаден е служебен профил.', ['username' => $result['username'], 'role' => $result['role']]);
        jsonOut($result, 201);
    }

    if ($method === 'POST' && $action === 'update_staff_user') {
        $staff = requireStaff(['admin']);
        $result = updateStaffUser($pdo, $input, $staff);
        auditEvent($pdo, $staff, 'staff', 'staff_user.updated', 'staff_user', (int)$result['id'], 'Променени са права или настройки на служебен профил.', ['username' => $result['username'], 'role' => $result['role'], 'is_active' => $result['is_active'], 'password_reset' => $result['password_reset']]);
        jsonOut($result);
    }

    if ($method === 'POST' && $action === 'pos_health') {
        $staff = requireStaff(['admin']);
        try {
            $health = checkPosGatewayConnection();
            auditEvent($pdo, $staff, 'staff', 'pos.connection_checked', 'pos_gateway', null, 'Успешна проверка на връзката с POS.');
            jsonOut($health);
        } catch (PosGatewayException $error) {
            auditEvent($pdo, $staff, 'staff', 'pos.connection_failed', 'pos_gateway', null, 'Неуспешна проверка на връзката с POS.', ['error_code' => $error->errorCode]);
            throw new ApiException($error->getMessage(), 503);
        } catch (GatewayNotConfiguredException $error) {
            auditEvent($pdo, $staff, 'staff', 'pos.connection_failed', 'pos_gateway', null, 'POS не е конфигуриран.', []);
            throw new ApiException($error->getMessage(), 503);
        }
    }

    if ($method === 'POST' && $action === 'pay_order') {
        $staff = requireStaff(['admin', 'cashier']);
        $result = payOrder($pdo, $input, $staff);
        $payment = $result['payment'] ?? [];
        auditEvent($pdo, $staff, 'staff', 'payment.attempt_processed', 'payment', (int)($payment['id'] ?? 0), 'Обработен е платежен опит.', ['order_id' => (int)($result['id'] ?? 0), 'status' => $payment['status'] ?? 'unknown', 'method' => $payment['payment_method'] ?? ($input['payment_method'] ?? null), 'provider' => $payment['provider'] ?? null, 'amount_eur' => (float)($result['total_eur'] ?? 0)]);
        jsonOut($result);
    }

    if ($method === 'POST' && $action === 'resolve_payment') {
        $staff = requireStaff(['admin']);
        $result = resolvePayment($pdo, $input, $staff);
        auditEvent($pdo, $staff, 'staff', 'payment.manually_resolved', 'payment', (int)($input['payment_id'] ?? 0), 'Администраторът извърши ръчна сверка на плащане.', ['decision' => $input['decision'] ?? null, 'order_id' => (int)($result['id'] ?? 0), 'note_provided' => trim((string)($input['note'] ?? '')) !== '']);
        jsonOut($result);
    }

    if ($method === 'POST' && $action === 'cancel_order') {
        $staff = requireStaff(['admin', 'cashier']);
        $result = cancelOrder($pdo, $input);
        auditEvent($pdo, $staff, 'staff', 'order.cancelled', 'order', (int)$result['id'], 'Поръчка е отказана от служител.', ['order_number' => $result['order_number'], 'released_items' => $result['released_items'], 'fifo_allocated_quantity' => $result['fifo_allocated_quantity']]);
        jsonOut($result);
    }

    if ($method === 'POST' && $action === 'cancel_all_pending_orders') {
        $staff = requireStaff(['admin']);
        $ids = $pdo->query("SELECT id FROM orders WHERE status = 'pending' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
        $cancelled = 0;
        $skipped = 0;
        foreach ($ids as $id) {
            try {
                cancelOrder($pdo, ['order_id' => (int)$id]);
                $cancelled++;
            } catch (ApiException $error) {
                $skipped++;
            }
        }
        auditEvent($pdo, $staff, 'staff', 'order.bulk_cancelled', 'order', 0, 'Администраторът отказа всички чакащи поръчки.', ['cancelled' => $cancelled, 'skipped' => $skipped]);
        jsonOut(['cancelled' => $cancelled, 'skipped' => $skipped]);
    }

    throw new ApiException('Непознат endpoint.', 404);
} catch (ApiException $error) {
    jsonOut(['error' => $error->getMessage()] + $error->extra, $error->httpStatus);
} catch (PDOException $error) {
    $requestId = (string)($GLOBALS['APP_REQUEST_ID'] ?? bin2hex(random_bytes(6)));
    error_log('[Preorder API ' . $requestId . '] PDO error: ' . $error->getMessage());
    $sqlState = (string)$error->getCode();
    if ($sqlState === '23505') {
        jsonOut(['error' => 'Записът вече съществува. Провери SKU или друга уникална стойност.', 'request_id' => $requestId], 409);
    }
    jsonOut(['error' => 'Възникна грешка при работа с базата данни.', 'request_id' => $requestId], 500);
} catch (Throwable $error) {
    $requestId = (string)($GLOBALS['APP_REQUEST_ID'] ?? bin2hex(random_bytes(6)));
    error_log('[Preorder API ' . $requestId . '] Unexpected error: ' . $error->getMessage());
    jsonOut(['error' => 'Възникна вътрешна грешка. Свържи се с администратор с този код: ' . $requestId, 'request_id' => $requestId], 500);
}
