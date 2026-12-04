<?php
declare(strict_types=1);

namespace Lynx\Controllers;

use Lynx\Response;

/**
 * MQTT-style HTTPS device stubs.
 * Paths match docs/mqtt-style-http-api.md — full ACL + MySQL later.
 *
 * Logical topics:
 *   lynx/{device_id}/state → POST /api/device/state
 *   lynx/{device_id}/cmd   → GET  /api/device/cmd (+ POST /api/device/cmd/ack)
 *   lynx/{device_id}/lwt   → POST /api/device/lwt
 */
final class DeviceController
{
    public static function state(): void
    {
        self::stubDevice('POST', '/api/device/state', 'lynx/{device_id}/state');
    }

    public static function cmd(): void
    {
        // Short poll default: when implemented, 204 if empty queue.
        Response::json([
            'error' => 'not_implemented',
            'message' => 'Device cmd poll stub — short poll / long-poll + device_command_queue next',
            'path' => '/api/device/cmd',
            'logical_topic' => 'lynx/{device_id}/cmd',
            'auth' => 'Authorization: Bearer <device_token> + X-Device-Id',
            'query' => ['wait_ms' => 0, 'limit' => 1],
        ], 501);
    }

    public static function cmdAck(): void
    {
        self::stubDevice('POST', '/api/device/cmd/ack', 'lynx/{device_id}/cmd');
    }

    public static function lwt(): void
    {
        self::stubDevice('POST', '/api/device/lwt', 'lynx/{device_id}/lwt');
    }

    private static function stubDevice(string $method, string $path, string $topic): void
    {
        Response::json([
            'error' => 'not_implemented',
            'message' => "Device {$method} stub — Bearer ACL + MySQL wired in next phase",
            'path' => $path,
            'logical_topic' => $topic,
            'auth' => 'Authorization: Bearer <device_token> + X-Device-Id',
        ], 501);
    }
}
