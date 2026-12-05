<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit("Not found\n"); }

try {
    require_once dirname(__DIR__) . '/backend/bootstrap.php';
} catch (Throwable $error) {
    fwrite(STDERR, "Configuration error: {$error->getMessage()}\n");
    exit(2);
}

if (!function_exists('proc_open')) {
    fwrite(STDERR, "PHP proc_open is required for pg_dump.\n");
    exit(2);
}

$backupDir = (string)(getenv('BACKUP_DIR') ?: '/var/backups/open-fest-shop');
if ($backupDir === '' || $backupDir[0] !== DIRECTORY_SEPARATOR) {
    fwrite(STDERR, "BACKUP_DIR must be an absolute path.\n"); exit(2);
}
$documentRoot = realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? ''));
$parent = realpath(dirname($backupDir));
if ($documentRoot && $parent && ($parent === $documentRoot || str_starts_with($parent, rtrim($documentRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR))) {
    fwrite(STDERR, "Backup directory must be outside the web document root.\n"); exit(2);
}
if (is_link($backupDir)) { fwrite(STDERR, "Backup directory must not be a symlink.\n"); exit(2); }
if (!is_dir($backupDir) && !mkdir($backupDir, 0700, true) && !is_dir($backupDir)) {
    fwrite(STDERR, "Cannot create backup directory.\n"); exit(2);
}
chmod($backupDir, 0700);
$backupRealPath = realpath($backupDir);
if ($backupRealPath === false || ($documentRoot && ($backupRealPath === $documentRoot || str_starts_with($backupRealPath, rtrim($documentRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)))) {
    fwrite(STDERR, "Backup directory resolves inside DOCUMENT_ROOT or cannot be resolved.\n"); exit(2);
}
$backupDir = $backupRealPath;

$host = (string)(getenv('DB_HOST') ?: '127.0.0.1');
$port = (string)(getenv('DB_PORT') ?: '5432');
$dbName = (string)(getenv('DB_NAME') ?: 'open_fest_shop');
$dbUser = (string)(getenv('DB_BACKUP_USER') ?: (getenv('DB_USER') ?: 'postgres'));
$dbPassEnv = getenv('DB_BACKUP_PASS');
$dbPass = $dbPassEnv !== false ? (string)$dbPassEnv : (string)(getenv('DB_PASS') ?: '');
$dumpBin = (string)(getenv('PG_DUMP_BIN') ?: 'pg_dump');
$stamp = gmdate('Ymd-His');
$target = $backupDir . '/preorder-' . $stamp . '.dump';

$command = [
    $dumpBin, '--format=custom', '--no-owner', '--no-acl', '--host=' . $host,
    '--port=' . $port, '--username=' . $dbUser, '--file=' . $target, $dbName,
];
$processEnv = [
    'PATH' => (string)(getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin'),
    'HOME' => (string)(getenv('HOME') ?: '/root'),
    'LANG' => (string)(getenv('LANG') ?: 'C'),
    'PGPASSWORD' => $dbPass,
    'PGCONNECT_TIMEOUT' => '10',
];
$process = proc_open($command, [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']], $pipes, null, $processEnv);
if (!is_resource($process)) { fwrite(STDERR, "Could not start pg_dump.\n"); exit(1); }
fclose($pipes[0]);
$stdout = stream_get_contents($pipes[1]); fclose($pipes[1]);
$stderr = stream_get_contents($pipes[2]); fclose($pipes[2]);
$exitCode = proc_close($process);
if ($exitCode !== 0 || !is_file($target) || filesize($target) < 100) {
    if (is_file($target)) unlink($target);
    fwrite(STDERR, "pg_dump failed (exit {$exitCode}). " . trim((string)$stderr) . "\n");
    exit(1);
}
chmod($target, 0600);

$retentionDays = max(1, min(3650, (int)(getenv('BACKUP_RETENTION_DAYS') ?: 14)));
$cutoff = time() - ($retentionDays * 86400);
foreach (glob($backupDir . '/preorder-*.dump') ?: [] as $oldFile) {
    if (is_link($oldFile) || !is_file($oldFile)) continue;
    $mtime = filemtime($oldFile);
    if ($mtime !== false && $mtime < $cutoff) @unlink($oldFile);
}

fwrite(STDOUT, "Backup completed: {$target}\n");
fwrite(STDOUT, "Size: " . number_format((int)filesize($target)) . " bytes\n");
fwrite(STDOUT, "Retention: {$retentionDays} days\n");
