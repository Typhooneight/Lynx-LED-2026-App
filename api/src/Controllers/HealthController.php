<?php
declare(strict_types=1);

namespace Lynx\Controllers;

use Lynx\Config;
use Lynx\Database;
use Lynx\DeviceTypes;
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
            'version' => '0.26.0-connection-status-ttl',
            'app_base' => Config::get('app_base'),
            'device_types' => DeviceTypes::catalog(),
            'db' => [
                'name_set' => $dbName !== '',
                'local_config' => $hasLocalConfig,
                'reachable' => $dbOk,
            ],
            'auth' => [
                'local' => true,
                'oauth' => \Lynx\Auth\OAuthService::providerStatus(),
                'device' => 'bearer+x-device-id',
            ],
            'device_api' => [
                'state' => 'POST /api/device/state',
                'cmd' => 'GET /api/device/cmd',
                'cmd_ack' => 'POST /api/device/cmd/ack',
                'lwt' => 'POST /api/device/lwt',
                'connection_status' => 'POST /api/device/connection-status',
                'ota_check' => 'GET /api/device/ota/check',
            ],
            'owner_api' => [
                'home' => 'GET|PUT /api/home',
                'home_locations' => 'GET|POST /api/home/locations',
                'home_location' => 'PATCH|DELETE /api/home/locations/{id}',
                'devices' => 'GET /api/devices',
                'state' => 'GET /api/devices/{id}/state',
                'presets' => 'GET /api/devices/{id}/presets',
                'save_preset' => 'PUT /api/devices/{id}/presets/{slot}',
                'fade' => 'PATCH /api/devices/{id}/fade',
                'channel_names' => 'PATCH /api/devices/{id}/channel-names',
                'colour_groups' => 'PUT /api/devices/{id}/colour-groups',
                'colour_cycle' => 'POST /api/devices/{id}/colour-cycle',
                'rename' => 'PATCH /api/devices/{id}',
                'commands' => 'POST /api/devices/{id}/commands',
                'claim' => 'POST /api/devices/claim',
                'release' => 'POST /api/devices/{id}/release',
                'share_create' => 'POST /api/devices/{id}/shares',
                'share_accept' => 'POST /api/devices/{id}/shares/accept',
                'share_list' => 'GET /api/devices/{id}/shares',
                'share_revoke' => 'POST /api/devices/{id}/shares/revoke',
            ],
            'admin_api' => [
                'inventory' => 'GET /api/admin/devices?device_type=',
                'register' => 'POST /api/admin/devices/register',
                'unregister' => 'POST|DELETE /api/admin/devices/{id}',
                'reissue_claim' => 'POST /api/admin/devices/{id}/reissue-claim',
                'ota_targets' => 'GET|POST /api/admin/ota/targets',
                'ota_nudge' => 'POST /api/admin/ota/targets/{id}/nudge',
                'ota_deactivate' => 'POST /api/admin/ota/targets/{id}/deactivate',
                'ota_auto' => 'GET|PUT|POST /api/admin/ota/auto',
                'firmware_releases' => 'GET /api/admin/firmware/releases?device_type=',
                'firmware_bin' => 'GET /api/admin/firmware/releases/{tag}/bin?device_type=',
                'firmware_flash_parts' => 'GET /api/admin/firmware/releases/{tag}/flash-parts?device_type=',
                'firmware_asset' => 'GET /api/admin/firmware/releases/{tag}/asset?device_type=&name=',
                'firmware_repos_add' => 'POST /api/admin/firmware/repositories',
                'firmware_repos_remove' => 'DELETE /api/admin/firmware/repositories/{device_type}',
                'firmware_repos_reset' => 'POST /api/admin/firmware/repositories/reset',
            ],

            'ts' => (int) round(microtime(true) * 1000),
        ]);
    }
}
