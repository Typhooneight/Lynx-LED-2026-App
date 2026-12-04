<?php
declare(strict_types=1);

/**
 * Lynx LED 2026 — API bootstrap (Ace Host / PHP).
 */

define('LYNX_ROOT', dirname(__DIR__));

spl_autoload_register(static function (string $class): void {
    $prefix = 'Lynx\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    $path = LYNX_ROOT . '/api/src/' . $relative . '.php';
    if (is_file($path)) {
        require $path;
    }
});

use Lynx\Config;
use Lynx\Response;

Config::load(LYNX_ROOT);

set_exception_handler(static function (Throwable $e): void {
    $message = Config::get('env') === 'development'
        ? $e->getMessage()
        : 'Internal server error';
    Response::json(['error' => 'server_error', 'message' => $message], 500);
});
