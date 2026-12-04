<?php
declare(strict_types=1);

namespace Lynx\Controllers;

use Lynx\Config;
use Lynx\Database;
use Lynx\Response;

final class HealthController
{
    public static function handle(): void
    {
        $hasLocalConfig = is_file(LYNX_ROOT . '/config/config.local.php');
        $dbName = (string) Config::get('db.name', '');
        $dbOk = false;

        try {
            $dbOk = Database::ping();
        } catch (\Throwable) {
            $dbOk = false;
        }

        Response::json([
            'ok' => true,
            'service' => 'lynx-led-api',
            'version' => '0.3.0-device-api',
            'app_base' => Config::get('app_base'),
            'db' => [
                'name_set' => $dbName !== '',
                'local_config' => $hasLocalConfig,
                'reachable' => $dbOk,
            ],
            'auth' => [
                'local' => true,
                'oauth' => ['google' => 'deferred', 'apple' => 'deferred'],
                'device' => 'bearer+x-device-id',
            ],
            'device_api' => [
                'state' => 'POST /api/device/state',
                'cmd' => 'GET /api/device/cmd',
                'cmd_ack' => 'POST /api/device/cmd/ack',
                'lwt' => 'POST /api/device/lwt',
            ],
            'ts' => (int) round(microtime(true) * 1000),
        ]);
    }
}
