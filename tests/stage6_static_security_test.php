<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$api = file_get_contents($root . '/backend/api.php');
$backup = file_get_contents($root . '/tools/backup_database.php');
$restore = file_get_contents($root . '/tools/restore_database.php');
$bootstrap = file_get_contents($root . '/backend/bootstrap.php');

$checks = [
    'auth_status selects session_version for session invalidation' => (bool)preg_match("/SELECT id, username, role, is_active, session_version FROM staff_users WHERE id = :id/", $api),
    'staff requests enforce HTTPS in production' => str_contains($api, 'requireHttpsForStaff();'),
    'same-origin validation compares the request scheme' => str_contains($api, '$originScheme !== $serverScheme'),
    'HSTS is evaluated after private .env bootstrap' => strpos($api, "require_once __DIR__ . '/bootstrap.php';") < strpos($api, "header('Strict-Transport-Security: max-age=15552000');"),
    'login throttle uses a typed interval parameter' => str_contains($api, "CAST(:block_seconds AS INTEGER) * INTERVAL '1 second'"),
    'request ID is exposed for support correlation' => str_contains($api, 'header(\'X-Request-ID: \' . $GLOBALS[\'APP_REQUEST_ID\']);'),
    'backup uses separate optional credentials' => str_contains($backup, 'DB_BACKUP_USER') && str_contains($backup, 'DB_BACKUP_PASS'),
    'restore uses separate optional credentials' => str_contains($restore, 'DB_RESTORE_USER') && str_contains($restore, 'DB_RESTORE_PASS'),
    'backup child process receives a reduced environment' => str_contains($backup, '\'PGPASSWORD\' => $dbPass') && !str_contains($backup, "getenv();"),
    'restore rejects an input symlink' => str_contains($restore, '$pathWasSymlink = is_link($pathArg);'),
    'application loads .env before setting timezone' => strpos($bootstrap, 'preorderLoadEnvFile') < strpos($bootstrap, 'date_default_timezone_set'),
];

$failed = false;
foreach ($checks as $label => $passed) {
    fwrite(STDOUT, ($passed ? 'PASS: ' : 'FAIL: ') . $label . "\n");
    if (!$passed) $failed = true;
}
fwrite(STDOUT, $failed ? "Stage 6 static security checks failed.\n" : "All Stage 6 static security checks passed.\n");
exit($failed ? 1 : 0);
