<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit("Not found\n"); }

try {
    require_once dirname(__DIR__) . '/backend/bootstrap.php';
} catch (Throwable $error) {
    fwrite(STDERR, "Configuration error: {$error->getMessage()}\n"); exit(2);
}

if (!function_exists('proc_open')) { fwrite(STDERR, "PHP proc_open is required for pg_restore.\n"); exit(2); }

$pathArg = $argv[1] ?? '';
$apply = in_array('--apply', $argv, true);
if ($pathArg === '') {
    fwrite(STDERR, "Usage: php tools/restore_database.php /path/to/preorder-YYYYMMDD-HHMMSS.dump [--apply]\n"); exit(2);
}
$pathWasSymlink = is_link($pathArg);
$path = realpath($pathArg);
$backupDir = realpath((string)(getenv('BACKUP_DIR') ?: '/var/backups/open-fest-shop'));
if ($pathWasSymlink || $path === false || !is_file($path) || is_link($path) || !str_ends_with($path, '.dump')) {
    fwrite(STDERR, "Backup path is not a regular .dump file.\n"); exit(2);
}
if ($backupDir === false || !str_starts_with($path, rtrim($backupDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
    fwrite(STDERR, "Restore file must be inside configured BACKUP_DIR.\n"); exit(2);
}
$restoreBin = (string)(getenv('PG_RESTORE_BIN') ?: 'pg_restore');
$host = (string)(getenv('DB_HOST') ?: '127.0.0.1');
$port = (string)(getenv('DB_PORT') ?: '5432');
$dbName = (string)(getenv('DB_NAME') ?: 'open_fest_shop');
$dbUser = (string)(getenv('DB_RESTORE_USER') ?: (getenv('DB_USER') ?: 'postgres'));
$dbPassEnv = getenv('DB_RESTORE_PASS');
$dbPass = $dbPassEnv !== false ? (string)$dbPassEnv : (string)(getenv('DB_PASS') ?: '');
$env = [
    'PATH' => (string)(getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin'),
    'HOME' => (string)(getenv('HOME') ?: '/root'),
    'LANG' => (string)(getenv('LANG') ?: 'C'),
    'PGPASSWORD' => $dbPass,
    'PGCONNECT_TIMEOUT' => '10',
];

if (!$apply) {
    $command = [$restoreBin, '--list', $path];
    $proc = proc_open($command, [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes, null, $env);
    if (!is_resource($proc)) { fwrite(STDERR, "Could not start pg_restore.\n"); exit(1); }
    fclose($pipes[0]); $out=stream_get_contents($pipes[1]); fclose($pipes[1]); $err=stream_get_contents($pipes[2]); fclose($pipes[2]); $code=proc_close($proc);
    if ($code !== 0) { fwrite(STDERR, trim((string)$err) . "\n"); exit(1); }
    fwrite(STDOUT, "Backup archive is readable. This was a dry run; no database changes were made.\n");
    fwrite(STDOUT, implode("\n", array_slice(explode("\n", (string)$out), 0, 25)) . "\n");
    fwrite(STDOUT, "To restore, add --apply. You must type the exact DB_NAME interactively.\n");
    exit(0);
}

fwrite(STDERR, "DANGER: this will overwrite matching objects in database '{$dbName}'. Stop the application and take a fresh backup first.\n");
fwrite(STDERR, "Type the exact database name '{$dbName}' to continue: ");
$confirmation = trim((string)fgets(STDIN));
if (!hash_equals($dbName, $confirmation)) { fwrite(STDERR, "Confirmation did not match. Nothing changed.\n"); exit(2); }

$command = [
    $restoreBin, '--clean', '--if-exists', '--no-owner', '--no-acl',
    '--exit-on-error', '--single-transaction', '--host=' . $host,
    '--port=' . $port, '--username=' . $dbUser, '--dbname=' . $dbName, $path,
];
$proc = proc_open($command, [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes, null, $env);
if (!is_resource($proc)) { fwrite(STDERR, "Could not start pg_restore.\n"); exit(1); }
fclose($pipes[0]); $out=stream_get_contents($pipes[1]); fclose($pipes[1]); $err=stream_get_contents($pipes[2]); fclose($pipes[2]); $code=proc_close($proc);
if ($code !== 0) { fwrite(STDERR, "Restore failed (exit {$code}). " . trim((string)$err) . "\n"); exit(1); }
fwrite(STDOUT, "Restore completed successfully. Verify the application before reopening traffic.\n");
