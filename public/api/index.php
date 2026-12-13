<?php
declare(strict_types=1);

/**
 * Front controller for /lynxdevices/api/*
 * Deploy: copy repo public/ + api/ + config/ under public_html/lynxdevices/
 * (or set document root / rewrite so this file serves /lynxdevices/api/).
 * Legacy /lynx_led → /lynxdevices: see deploy/lynx_led-redirect/.
 */

require dirname(__DIR__, 2) . '/api/bootstrap.php';

use Lynx\Router;

header('X-Content-Type-Options: nosniff');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
    header('Access-Control-Allow-Headers: Authorization, Content-Type, X-Device-Id, X-Device-Token');
    header('Access-Control-Max-Age: 86400');
    http_response_code(204);
    exit;
}

// Same-origin SPA by default; loosen only if you host UI elsewhere.
header('Access-Control-Allow-Origin: *');

$router = new Router();
require dirname(__DIR__, 2) . '/api/routes.php';

$uri = $_SERVER['REQUEST_URI'] ?? '/';
$router->dispatch($_SERVER['REQUEST_METHOD'] ?? 'GET', $uri);
