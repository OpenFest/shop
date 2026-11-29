<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/backend/config/env_loader.php';

function envTestAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $message);
    }
    echo "PASS: {$message}\n";
}

function envTestExpectFailure(callable $callback, string $message): void
{
    try {
        $callback();
    } catch (Throwable) {
        echo "PASS: {$message}\n";
        return;
    }
    throw new RuntimeException('FAIL: expected failure: ' . $message);
}

$root = sys_get_temp_dir() . '/preorder-env-test-' . bin2hex(random_bytes(6));
$public = $root . '/public';
$private = $root . '/private';
mkdir($root, 0700, true);
mkdir($public, 0700);
mkdir($private, 0700);

try {
    $envPath = $private . '/mypos.env';
    $contents = implode("\n", [
        '# test configuration',
        'PREORDER_TEST_EMPTY=',
        'PREORDER_TEST_SPACES="Оператор 1"',
        'PREORDER_TEST_HASH=abc#123',
        'PREORDER_TEST_EQUALS=abc=def',
        'PREORDER_TEST_JSON={"X-Test":"one"}',
        'PREORDER_TEST_QUOTED="said \"hello\""',
        'PREORDER_TEST_EXISTING=from-file',
        '',
    ]);
    file_put_contents($envPath, $contents);
    chmod($envPath, 0640);
    putenv('PREORDER_TEST_EXISTING=from-process');

    $result = preorderLoadEnvFile($envPath, $public);
    envTestAssert($result['loaded'] === 6, 'loads defined variables');
    envTestAssert($result['skipped_existing'] === 1, 'preserves existing process environment');
    envTestAssert(getenv('PREORDER_TEST_EMPTY') === '', 'loads an empty value');
    envTestAssert(getenv('PREORDER_TEST_SPACES') === 'Оператор 1', 'preserves quoted spaces and UTF-8');
    envTestAssert(getenv('PREORDER_TEST_HASH') === 'abc#123', 'preserves hash characters in values');
    envTestAssert(getenv('PREORDER_TEST_EQUALS') === 'abc=def', 'splits only at the first equals sign');
    envTestAssert(getenv('PREORDER_TEST_JSON') === '{"X-Test":"one"}', 'preserves JSON values');
    envTestAssert(getenv('PREORDER_TEST_QUOTED') === 'said "hello"', 'supports escaped double quotes');
    envTestAssert(getenv('PREORDER_TEST_EXISTING') === 'from-process', 'does not overwrite process-level values');

    $insideDocroot = $public . '/leaked.env';
    file_put_contents($insideDocroot, "PREORDER_TEST_LEAK=1\n");
    chmod($insideDocroot, 0640);
    envTestExpectFailure(
        static fn() => preorderLoadEnvFile($insideDocroot, $public),
        'rejects .env files inside document root'
    );

    $worldReadable = $private . '/world-readable.env';
    file_put_contents($worldReadable, "PREORDER_TEST_WORLD=1\n");
    chmod($worldReadable, 0644);
    envTestExpectFailure(
        static fn() => preorderLoadEnvFile($worldReadable, $public),
        'rejects world-accessible .env files'
    );

    $duplicate = $private . '/duplicate.env';
    file_put_contents($duplicate, "PREORDER_TEST_DUP=1\nPREORDER_TEST_DUP=2\n");
    chmod($duplicate, 0640);
    envTestExpectFailure(
        static fn() => preorderLoadEnvFile($duplicate, $public),
        'rejects duplicate keys'
    );

    $malformed = $private . '/malformed.env';
    file_put_contents($malformed, "NOT_A_VALID_LINE\n");
    chmod($malformed, 0640);
    envTestExpectFailure(
        static fn() => preorderLoadEnvFile($malformed, $public),
        'rejects malformed lines'
    );

    $relative = 'relative/mypos.env';
    envTestExpectFailure(
        static fn() => preorderLoadEnvFile($relative, $public),
        'requires an absolute path'
    );

    echo "\nAll .env loader tests passed.\n";
} finally {
    putenv('PREORDER_TEST_EXISTING');
    foreach (['PREORDER_TEST_EMPTY', 'PREORDER_TEST_SPACES', 'PREORDER_TEST_HASH', 'PREORDER_TEST_EQUALS', 'PREORDER_TEST_JSON', 'PREORDER_TEST_QUOTED', 'PREORDER_TEST_LEAK', 'PREORDER_TEST_WORLD', 'PREORDER_TEST_DUP'] as $key) {
        putenv($key);
        unset($_ENV[$key], $_SERVER[$key]);
    }
    foreach (glob($private . '/*') ?: [] as $file) {
        @unlink($file);
    }
    foreach (glob($public . '/*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($private);
    @rmdir($public);
    @rmdir($root);
}
