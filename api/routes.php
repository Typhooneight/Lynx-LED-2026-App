<?php
declare(strict_types=1);

use Lynx\Controllers\AuthController;
use Lynx\Controllers\DeviceController;
use Lynx\Controllers\HealthController;
use Lynx\Router;

/** @var Router $router */
$router->get('/health', [HealthController::class, 'handle']);
$router->get('/healthz', [HealthController::class, 'handle']);

// Human auth stubs (session / JWT — implement next)
$router->post('/auth/login', [AuthController::class, 'login']);
$router->post('/auth/logout', [AuthController::class, 'logout']);
$router->get('/auth/me', [AuthController::class, 'me']);
$router->post('/auth/change-password', [AuthController::class, 'changePassword']);

// MQTT-style HTTPS device stubs (not a broker)
$router->post('/device/state', [DeviceController::class, 'state']);
$router->get('/device/cmd', [DeviceController::class, 'cmd']);
$router->post('/device/cmd/ack', [DeviceController::class, 'cmdAck']);
$router->post('/device/lwt', [DeviceController::class, 'lwt']);
