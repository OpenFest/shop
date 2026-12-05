<?php
declare(strict_types=1);

final class GatewayNotConfiguredException extends RuntimeException {}

function loadPosAdapter(): void
{
    $path = trim((string)(getenv('POS_ADAPTER_PATH') ?: ''));
    $realPath = $path !== '' && $path[0] === DIRECTORY_SEPARATOR ? realpath($path) : false;
    if ($realPath === false || !is_file($realPath) || !is_readable($realPath)) {
        throw new GatewayNotConfiguredException('POS адаптерът не е конфигуриран или не е достъпен.');
    }

    $roots = [realpath(dirname(__DIR__, 2)), realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? ''))];
    foreach ($roots as $root) {
        if ($root !== false && ($realPath === $root || str_starts_with($realPath, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR))) {
            throw new GatewayNotConfiguredException('POS адаптерът трябва да е извън публичната директория на приложението.');
        }
    }

    try {
        require_once $realPath;
    } catch (Throwable $error) {
        error_log('[Open Fest POS adapter] ' . $error->getMessage());
        throw new GatewayNotConfiguredException('POS адаптерът не може да бъде зареден.');
    }
    if (!class_exists('PosJsonRpcGateway', false) || !class_exists('PosGatewayException', false)
        || !is_callable(['PosJsonRpcGateway', 'charge']) || !is_callable(['PosJsonRpcGateway', 'healthCheck'])
        || !is_subclass_of('PosGatewayException', RuntimeException::class)) {
        throw new GatewayNotConfiguredException('POS адаптерът не предоставя очаквания интерфейс.');
    }
}
