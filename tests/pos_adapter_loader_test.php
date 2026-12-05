<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/backend/lib/pos_adapter.php';

function expectUnavailable(string $path, string $label): void
{
    putenv('POS_ADAPTER_PATH=' . $path);
    try {
        loadPosAdapter();
        throw new RuntimeException("FAIL: {$label}");
    } catch (GatewayNotConfiguredException $error) {
        echo "PASS: {$label}\n";
    }
}

$directory = sys_get_temp_dir() . '/open-fest-pos-test-' . bin2hex(random_bytes(8));
if (!mkdir($directory, 0700)) {
    throw new RuntimeException('Unable to create the test directory.');
}
$emptyAdapter = $directory . '/empty.php';
$validAdapter = $directory . '/valid.php';

try {
    expectUnavailable('', 'missing adapter is rejected');
    expectUnavailable('relative.php', 'relative adapter path is rejected');
    expectUnavailable(dirname(__DIR__) . '/backend/api.php', 'adapter inside project web root is rejected');

    file_put_contents($emptyAdapter, "<?php\n");
    expectUnavailable($emptyAdapter, 'adapter with missing interface is rejected');

    file_put_contents($validAdapter, <<<'PHP'
<?php
class PosGatewayException extends RuntimeException {}
class PosJsonRpcGateway {
    public static function charge(): array { return ['outcome' => 'approved']; }
    public static function healthCheck(): array { return ['online' => true]; }
}
PHP);
    putenv('POS_ADAPTER_PATH=' . $validAdapter);
    loadPosAdapter();
    if (PosJsonRpcGateway::healthCheck() !== ['online' => true]) {
        throw new RuntimeException('FAIL: external adapter was not loaded');
    }
    echo "PASS: external adapter loads and exposes the gateway interface\n";
} finally {
    putenv('POS_ADAPTER_PATH');
    if (is_file($emptyAdapter)) unlink($emptyAdapter);
    if (is_file($validAdapter)) unlink($validAdapter);
    rmdir($directory);
}
