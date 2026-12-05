<?php
declare(strict_types=1);

/**
 * Purge non-essential audit rows older than AUDIT_RETENTION_DAYS.
 *
 * Usage: php tools/purge_audit_log.php [--apply]
 * Without --apply the tool only reports how many rows would be deleted.
 *
 * Only the event families below are purged. Everything else (payments, orders,
 * stock adjustments, price/catalog edits, staff accounts, settings) is kept forever.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit("Not found\n"); }
try { require_once dirname(__DIR__) . '/backend/bootstrap.php'; }
catch (Throwable $error) { fwrite(STDERR, "Bootstrap: FAILED - {$error->getMessage()}\n"); exit(1); }

const PURGEABLE_EVENT_PATTERNS = ['auth.%', 'pos.%', 'catalog.image_%', 'catalog.primary_image_changed', 'stock.fifo_reallocated'];

$apply = in_array('--apply', $argv ?? [], true);
$days = (int)(getenv('AUDIT_RETENTION_DAYS') ?: 365);
if ($days < 30 || $days > 3650) {
    fwrite(STDERR, "AUDIT_RETENTION_DAYS must be between 30 and 3650.\n");
    exit(1);
}

try {
    $pdo = new PDO(
        sprintf('pgsql:host=%s;port=%s;dbname=%s', getenv('DB_HOST') ?: '127.0.0.1', getenv('DB_PORT') ?: '5432', getenv('DB_NAME') ?: 'open_fest_shop'),
        getenv('DB_USER') ?: 'postgres',
        getenv('DB_PASS') ?: '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $conditions = [];
    $params = [':days' => $days];
    foreach (PURGEABLE_EVENT_PATTERNS as $index => $pattern) {
        $conditions[] = "event_key LIKE :p{$index}";
        $params[":p{$index}"] = $pattern;
    }
    $where = "created_at < NOW() - (CAST(:days AS INTEGER) * INTERVAL '1 day') AND (" . implode(' OR ', $conditions) . ')';

    $count = $pdo->prepare("SELECT COUNT(*) FROM audit_log WHERE {$where}");
    $count->execute($params);
    $matching = (int)$count->fetchColumn();
    fwrite(STDOUT, sprintf("Purgeable audit rows older than %d days: %d\n", $days, $matching));

    if (!$apply) {
        fwrite(STDOUT, "Dry run. Re-run with --apply to delete them.\n");
        exit(0);
    }
    $delete = $pdo->prepare("DELETE FROM audit_log WHERE {$where}");
    $delete->execute($params);
    fwrite(STDOUT, sprintf("Deleted: %d\n", $delete->rowCount()));
} catch (Throwable $error) {
    fwrite(STDERR, 'Purge failed: ' . $error->getMessage() . "\n");
    exit(1);
}
