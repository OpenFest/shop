<?php
declare(strict_types=1);

/**
 * CLI-only helper for creating an initial staff account.
 * Usage:
 *   STAFF_USERNAME=admin STAFF_ROLE=admin STAFF_PASSWORD='long-password' php create_staff.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("Not found\n");
}

try {
    require_once dirname(__DIR__) . '/backend/bootstrap.php';
} catch (Throwable $error) {
    fwrite(STDERR, "Application configuration error: {$error->getMessage()}\n");
    exit(2);
}

function envRequired(string $key): string
{
    $value = getenv($key);
    if ($value === false || trim($value) === '') {
        fwrite(STDERR, "Missing required environment variable: {$key}\n");
        exit(2);
    }
    return trim($value);
}

$username = envRequired('STAFF_USERNAME');
$password = envRequired('STAFF_PASSWORD');
$role = strtolower(trim(getenv('STAFF_ROLE') ?: 'admin'));

if (!in_array($role, ['admin', 'cashier'], true)) {
    fwrite(STDERR, "STAFF_ROLE must be admin or cashier.\n");
    exit(2);
}
if (strlen($username) > 80 || !preg_match('/^[\pL\pN._-]+$/u', $username)) {
    fwrite(STDERR, "Username must be 1-80 letters, numbers, dot, underscore or hyphen.\n");
    exit(2);
}
if (strlen($password) < 12 || strlen($password) > 4096) {
    fwrite(STDERR, "Password must contain at least 12 characters.\n");
    exit(2);
}

$dsn = sprintf(
    'pgsql:host=%s;port=%s;dbname=%s',
    getenv('DB_HOST') ?: '127.0.0.1',
    getenv('DB_PORT') ?: '5432',
    getenv('DB_NAME') ?: 'open_fest_shop'
);

try {
    $pdo = new PDO($dsn, getenv('DB_USER') ?: 'postgres', getenv('DB_PASS') ?: '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    $hash = password_hash($password, PASSWORD_DEFAULT);
    if ($hash === false) {
        throw new RuntimeException('Password hashing failed.');
    }

    $stmt = $pdo->prepare("
        INSERT INTO staff_users (username, password_hash, role, is_active)
        VALUES (:username, :password_hash, :role, TRUE)
        ON CONFLICT DO NOTHING
        RETURNING id
    ");
    $stmt->execute([
        ':username' => $username,
        ':password_hash' => $hash,
        ':role' => $role,
    ]);

    $id = $stmt->fetchColumn();
    if ($id === false) {
        fwrite(STDERR, "A staff account with this username already exists. No changes made.\n");
        exit(1);
    }

    try {
        $audit = $pdo->prepare("INSERT INTO audit_log (actor_type, event_key, entity_type, entity_id, summary, details) VALUES ('system', 'staff_user.created_cli', 'staff_user', :id, 'Създаден е служебен профил чрез CLI.', CAST(:details AS jsonb))");
        $audit->execute([':id' => (string)$id, ':details' => json_encode(['username' => $username, 'role' => $role], JSON_UNESCAPED_UNICODE)]);
    } catch (Throwable $auditError) {
        error_log('[Preorder staff CLI audit] ' . $auditError->getMessage());
    }
    fwrite(STDOUT, "Created staff account #{$id} ({$username}, {$role}).\n");
} catch (Throwable $error) {
    fwrite(STDERR, "Could not create staff account: {$error->getMessage()}\n");
    exit(1);
}
