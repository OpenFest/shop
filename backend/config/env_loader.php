<?php
declare(strict_types=1);

/**
 * Minimal, dependency-free .env loader for the Pre-order application.
 *
 * Security properties:
 * - Requires an absolute path to a regular, readable, non-symlink file.
 * - Refuses files inside the active web document root.
 * - Refuses group-writable, group-executable or world-accessible files.
 * - Enforces a small maximum file size and strict KEY=value syntax.
 * - Does not execute PHP, shell commands, interpolation or variable expansion.
 * - Existing process environment variables take precedence over .env values.
 */

function preorderParseEnvValue(string $rawValue, int $lineNumber): string
{
    $value = trim($rawValue);
    if ($value === '') {
        return '';
    }

    $first = $value[0];
    if ($first !== '"' && $first !== "'") {
        // Inline comments are deliberately not supported; a # inside a value
        // (for example a password) remains part of the value. Use full-line comments.
        if (str_contains($value, "\0") || str_contains($value, "\n") || str_contains($value, "\r")) {
            throw new RuntimeException("Invalid control character in .env value on line {$lineNumber}.");
        }
        return $value;
    }

    if (strlen($value) < 2 || $value[strlen($value) - 1] !== $first) {
        throw new RuntimeException("Unclosed quoted .env value on line {$lineNumber}.");
    }

    $inner = substr($value, 1, -1);
    if (str_contains($inner, "\0") || str_contains($inner, "\n") || str_contains($inner, "\r")) {
        throw new RuntimeException("Multiline or NUL .env values are not supported (line {$lineNumber}).");
    }

    if ($first === "'") {
        // Single quotes only escape a single quote or a backslash.
        return str_replace(["\\\\", "\\'"], ["\\", "'"], $inner);
    }

    // Double quotes support a deliberately small escape set.
    $decoded = preg_replace_callback('/\\\\([\\\\"nrt])/', static function (array $match): string {
        return match ($match[1]) {
            '\\' => '\\',
            '"' => '"',
            'n' => "\n",
            'r' => "\r",
            't' => "\t",
        };
    }, $inner) ?? $inner;
    if (str_contains($decoded, "\n") || str_contains($decoded, "\r") || str_contains($decoded, "\0")) {
        throw new RuntimeException("Escaped line breaks and NUL bytes are not supported in .env values (line {$lineNumber}).");
    }
    return $decoded;
}

/**
 * Load an environment file into getenv()/putenv().
 * Values already provided by the operating system, Apache or PHP-FPM are kept.
 *
 * @return array{loaded:int, skipped_existing:int, path:string}
 */
function preorderLoadEnvFile(string $path, ?string $documentRoot = null): array
{
    if ($path === '' || $path[0] !== DIRECTORY_SEPARATOR) {
        throw new RuntimeException('The .env path must be an absolute filesystem path.');
    }
    if (is_link($path)) {
        throw new RuntimeException('The .env file must not be a symbolic link.');
    }

    $realPath = realpath($path);
    if ($realPath === false || !is_file($realPath) || !is_readable($realPath)) {
        throw new RuntimeException('The application .env file is missing or not readable: ' . $path);
    }

    $documentRoot = $documentRoot ?? (string)($_SERVER['DOCUMENT_ROOT'] ?? '');
    if ($documentRoot !== '') {
        $realDocumentRoot = realpath($documentRoot);
        if ($realDocumentRoot !== false) {
            $root = rtrim($realDocumentRoot, DIRECTORY_SEPARATOR);
            if ($realPath === $root || str_starts_with($realPath, $root . DIRECTORY_SEPARATOR)) {
                throw new RuntimeException('The .env file must be stored outside the web document root.');
            }
        }
    }

    $permissions = fileperms($realPath);
    if ($permissions === false) {
        throw new RuntimeException('Cannot inspect .env file permissions.');
    }
    // Allow 0640 (root:Apache-group) or 0600, but reject group write/execute
    // and every permission bit for "other" users.
    if (($permissions & 0027) !== 0 || ($permissions & 07000) !== 0) {
        throw new RuntimeException('Unsafe .env permissions. Use 0640 or 0600 and grant the PHP user read access through its group/owner.');
    }

    $directoryPermissions = fileperms(dirname($realPath));
    if ($directoryPermissions === false || ($directoryPermissions & 0022) !== 0) {
        throw new RuntimeException('The .env parent directory must not be group-writable or world-writable.');
    }

    $size = filesize($realPath);
    if ($size === false || $size > 65536) {
        throw new RuntimeException('The .env file is too large (maximum 64 KB).');
    }

    $lines = file($realPath, FILE_IGNORE_NEW_LINES);
    if ($lines === false) {
        throw new RuntimeException('Unable to read the application .env file.');
    }

    $seen = [];
    $loaded = 0;
    $skippedExisting = 0;

    foreach ($lines as $index => $line) {
        $lineNumber = $index + 1;
        if ($index === 0) {
            $line = preg_replace('/^\\xEF\\xBB\\xBF/', '', $line) ?? $line;
        }

        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '#')) {
            continue;
        }

        if (str_starts_with($trimmed, 'export ')) {
            $trimmed = ltrim(substr($trimmed, 7));
        }

        $separator = strpos($trimmed, '=');
        if ($separator === false) {
            throw new RuntimeException("Invalid .env syntax on line {$lineNumber}; expected KEY=value.");
        }

        $key = trim(substr($trimmed, 0, $separator));
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key)) {
            throw new RuntimeException("Invalid .env key on line {$lineNumber}.");
        }
        if (isset($seen[$key])) {
            throw new RuntimeException("Duplicate .env key '{$key}' on line {$lineNumber}.");
        }
        $seen[$key] = true;

        $rawValue = substr($trimmed, $separator + 1);
        $value = preorderParseEnvValue($rawValue, $lineNumber);

        if (getenv($key) !== false) {
            $skippedExisting++;
            continue;
        }

        if (!putenv($key . '=' . $value)) {
            throw new RuntimeException("Unable to register .env key '{$key}'.");
        }
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
        $loaded++;
    }

    return [
        'loaded' => $loaded,
        'skipped_existing' => $skippedExisting,
        'path' => $realPath,
    ];
}
