<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit("Not found\n"); }
try { require_once dirname(__DIR__) . '/backend/bootstrap.php'; }
catch (Throwable $error) { fwrite(STDERR, "Bootstrap: FAILED - {$error->getMessage()}\n"); exit(1); }
require_once dirname(__DIR__) . '/backend/lib/pos_adapter.php';
$failed = false;
$check = static function (string $label, bool $ok) use (&$failed): void {
    fwrite(STDOUT, sprintf("%-34s %s\n", $label, $ok ? 'OK' : 'FAILED'));
    if (!$ok) $failed = true;
};
foreach (['pdo_pgsql','curl','json','openssl'] as $extension) $check('PHP extension: ' . $extension, extension_loaded($extension));
$hasProcOpen = function_exists('proc_open');
$check('PHP proc_open for backup/restore', $hasProcOpen);
if ($hasProcOpen) {
    $runClientVersion = static function (string $binary): bool {
        $process = @proc_open([$binary, '--version'], [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']], $pipes, null, [
            'PATH' => (string)(getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin'),
            'LANG' => 'C',
        ]);
        if (!is_resource($process)) return false;
        fclose($pipes[0]);
        stream_get_contents($pipes[1]); fclose($pipes[1]);
        stream_get_contents($pipes[2]); fclose($pipes[2]);
        return proc_close($process) === 0;
    };
    $check('pg_dump client', $runClientVersion((string)(getenv('PG_DUMP_BIN') ?: 'pg_dump')));
    $check('pg_restore client', $runClientVersion((string)(getenv('PG_RESTORE_BIN') ?: 'pg_restore')));
}
$secret = (string)(getenv('APP_SECRET') ?: '');
$check('APP_SECRET >= 32 bytes', strlen($secret) >= 32 && !str_starts_with($secret, 'REPLACE_'));
$appEnv = strtolower((string)(getenv('APP_ENV') ?: 'production'));
$check('APP_ENV valid', in_array($appEnv, ['production','staging'], true));
$timezone = (string)(getenv('APP_TIMEZONE') ?: 'Europe/Sofia');
try { new DateTimeZone($timezone); $check('APP_TIMEZONE valid', true); } catch (Throwable) { $check('APP_TIMEZONE valid', false); }
if (extension_loaded('pdo_pgsql')) {
    try {
        $dsn=sprintf('pgsql:host=%s;port=%s;dbname=%s',getenv('DB_HOST')?:'127.0.0.1',getenv('DB_PORT')?:'5432',getenv('DB_NAME')?:'open_fest_shop');
        $pdo=new PDO($dsn,getenv('DB_USER')?:'postgres',getenv('DB_PASS')?:'', [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_TIMEOUT=>5]);
        $check('PostgreSQL connection', true);
        foreach (['audit_log','staff_login_throttles','payments','stock_movements','product_variants','orders'] as $table) {
            $stmt=$pdo->prepare("SELECT to_regclass(:table_name)"); $stmt->execute([':table_name'=>'public.'.$table]);
            $check('DB table: '.$table, $stmt->fetchColumn() !== null);
        }
    } catch (Throwable $error) { $check('PostgreSQL connection/schema', false); fwrite(STDERR, $error->getMessage()."\n"); }
}
$mock = strtolower(trim((string)(getenv('POS_MOCK_ENABLED') ?: '0')));
$check('Production POS mock disabled', $appEnv !== 'production' || !in_array($mock,['1','true','yes','on'],true));
if (strtolower(trim((string)(getenv('POS_MODE') ?: 'jsonrpc'))) === 'jsonrpc') {
    try { loadPosAdapter(); $check('Private POS adapter', true); }
    catch (GatewayNotConfiguredException $error) { $check('Private POS adapter', false); fwrite(STDERR, $error->getMessage() . "\n"); }
}
$backupDir=(string)(getenv('BACKUP_DIR')?:'/var/backups/open-fest-shop');
$docRoot=realpath((string)($_SERVER['DOCUMENT_ROOT']??''));
$backupReal=realpath($backupDir);
$outside = $backupReal !== false && (!$docRoot || !($backupReal === $docRoot || str_starts_with($backupReal,rtrim($docRoot,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR)));
$check('Backup directory exists/outside webroot', $outside && is_writable($backupReal));
fwrite(STDOUT, $failed ? "\nHealth check FAILED. Do not reopen cashier until fixed.\n" : "\nHealth check passed. This is not a substitute for a controlled live POS test.\n");
exit($failed?1:0);
