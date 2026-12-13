<?php
declare(strict_types=1);

namespace Lynx\Controllers;

use Lynx\Activity;
use Lynx\Auth\DeviceAuth;
use Lynx\Config;
use Lynx\Database;
use Lynx\Provisioning;
use Lynx\Request;
use Lynx\Response;
use Lynx\SchemaPatch;
use PDO;

/**
 * MQTT-style HTTPS device API (not a broker).
 *
 * Logical topics:
 *   lynx/{device_id}/state → POST /api/device/state
 *   lynx/{device_id}/cmd   → GET  /api/device/cmd (+ POST /api/device/cmd/ack)
 *   lynx/{device_id}/lwt   → POST /api/device/lwt
 */
final class DeviceController
{
    private const CHANNEL_COUNT = 16;
    private const CHANNEL_MAX = 4095;

    public static function state(): void
    {
        self::ensureDb();
        SchemaPatch::ensureConnectionStatus();
        $device = DeviceAuth::requireDevice();
        $body = Request::jsonBody();

        self::assertBodyDeviceId($body, (string) $device['id']);
        self::assertVersion($body);

        if (!array_key_exists('ts', $body) || !is_numeric($body['ts'])) {
            Response::error('invalid_body', 'ts (unix ms) is required', 400);
        }
        if (!array_key_exists('online', $body) || !is_bool($body['online'])) {
            Response::error('invalid_body', 'online (bool) is required', 400);
        }
        if (!array_key_exists('power_on', $body) || !is_bool($body['power_on'])) {
            Response::error('invalid_body', 'power_on (bool) is required', 400);
        }
        if (!array_key_exists('master', $body) || (!is_int($body['master']) && !is_numeric($body['master']))) {
            Response::error('invalid_body', 'master (0..100) is required', 400);
        }

        $master = (int) $body['master'];
        if ($master < 0 || $master > 100) {
            Response::error('invalid_body', 'master must be 0..100', 400);
        }

        $channels = self::validateChannels($body['channels'] ?? null);
        $fadeMs = isset($body['fade_ms']) ? (int) $body['fade_ms'] : 1000;
        if ($fadeMs < 0) {
            Response::error('invalid_body', 'fade_ms must be >= 0', 400);
        }

        $activePreset = null;
        if (array_key_exists('active_preset', $body) && $body['active_preset'] !== null) {
            $activePreset = (int) $body['active_preset'];
            if ($activePreset < 1 || $activePreset > 12) {
                Response::error('invalid_body', 'active_preset must be 1..12 or null', 400);
            }
        }

        $colourGroups = $body['colour_groups'] ?? [];
        if (!is_array($colourGroups)) {
            Response::error('invalid_body', 'colour_groups must be an array', 400);
        }

        $firmware = isset($body['firmware_version']) ? trim((string) $body['firmware_version']) : null;
        if ($firmware === '') {
            $firmware = null;
        }
        if ($firmware !== null && strlen($firmware) > 64) {
            Response::error('invalid_body', 'firmware_version too long', 400);
        }

        $online = (bool) $body['online'];
        $now = self::nowMs();
        $pdo = Database::pdo();
        $prevStatus = (string) $device['status'];
        $newStatus = $prevStatus;
        if ($online && in_array($prevStatus, ['claimed', 'offline'], true)) {
            $newStatus = 'online';
        } elseif (!$online && in_array($prevStatus, ['claimed', 'online'], true)) {
            $newStatus = 'offline';
        }

        $connectionStatus = null;
        if (array_key_exists('connection_status', $body)) {
            $connectionStatus = Provisioning::normalizeConnectionStatus($body['connection_status']);
            if ($connectionStatus === null) {
                Response::error(
                    'invalid_body',
                    'connection_status must be one of: ' . implode(', ', Provisioning::CONNECTION_STATUSES),
                    400
                );
            }
        } elseif ($online) {
            // Successful state POST implies device reached Ace Host.
            $connectionStatus = 'connected_server';
        }

        $pdo->beginTransaction();
        try {
            $channelsJson = json_encode($channels, JSON_UNESCAPED_SLASHES);
            $colourJson = json_encode($colourGroups, JSON_UNESCAPED_SLASHES);
            $rawJson = json_encode($body, JSON_UNESCAPED_SLASHES);

            $upsert = $pdo->prepare(
                'INSERT INTO device_state
                    (device_id, master_level, power_on, active_preset, fade_ms,
                     channels_json, channel_names_json, colour_groups_json, raw_state_json, updated_at)
                 VALUES
                    (:device_id, :master_level, :power_on, :active_preset, :fade_ms,
                     :channels_json, NULL, :colour_groups_json, :raw_state_json, :updated_at)
                 ON DUPLICATE KEY UPDATE
                    master_level = VALUES(master_level),
                    power_on = VALUES(power_on),
                    active_preset = VALUES(active_preset),
                    fade_ms = VALUES(fade_ms),
                    channels_json = VALUES(channels_json),
                    colour_groups_json = VALUES(colour_groups_json),
                    raw_state_json = VALUES(raw_state_json),
                    updated_at = VALUES(updated_at)'
            );
            $upsert->execute([
                ':device_id' => $device['id'],
                ':master_level' => $master,
                ':power_on' => $body['power_on'] ? 1 : 0,
                ':active_preset' => $activePreset,
                ':fade_ms' => $fadeMs,
                ':channels_json' => $channelsJson,
                ':colour_groups_json' => $colourJson,
                ':raw_state_json' => $rawJson,
                ':updated_at' => $now,
            ]);

            if ($connectionStatus !== null) {
                $upd = $pdo->prepare(
                    'UPDATE devices
                     SET last_seen_at = :last_seen_at,
                         updated_at = :updated_at,
                         status = :status,
                         connection_status = :connection_status,
                         connection_status_updated_at = :connection_status_updated_at,
                         firmware_version = COALESCE(:firmware_version, firmware_version)
                     WHERE id = :id'
                );
                $upd->execute([
                    ':last_seen_at' => $now,
                    ':updated_at' => $now,
                    ':status' => $newStatus,
                    ':connection_status' => $connectionStatus,
                    ':connection_status_updated_at' => $now,
                    ':firmware_version' => $firmware,
                    ':id' => $device['id'],
                ]);
            } else {
                $upd = $pdo->prepare(
                    'UPDATE devices
                     SET last_seen_at = :last_seen_at,
                         updated_at = :updated_at,
                         status = :status,
                         firmware_version = COALESCE(:firmware_version, firmware_version)
                     WHERE id = :id'
                );
                $upd->execute([
                    ':last_seen_at' => $now,
                    ':updated_at' => $now,
                    ':status' => $newStatus,
                    ':firmware_version' => $firmware,
                    ':id' => $device['id'],
                ]);
            }

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        if ($newStatus === 'online' && $prevStatus !== 'online') {
            Activity::log('device.online', null, (string) $device['id'], [
                'from' => $prevStatus,
                'heartbeat' => !empty($body['heartbeat']),
            ]);
        } elseif ($newStatus === 'offline' && $prevStatus !== 'offline') {
            Activity::log('device.offline', null, (string) $device['id'], [
                'from' => $prevStatus,
                'via' => 'state',
            ]);
        }

        $resp = ['ok' => true, 'server_ts' => $now];
        if ($connectionStatus !== null) {
            $resp['connection_status'] = $connectionStatus;
            $resp['connection_status_label'] = Provisioning::connectionStatusLabel($connectionStatus);
        }
        Response::json($resp);
    }

    /**
     * POST /api/device/connection-status
     * Lightweight Wi-Fi / SoftAP / server progress report (device Bearer auth).
     */
    public static function connectionStatus(): void
    {
        self::ensureDb();
        SchemaPatch::ensureConnectionStatus();
        $device = DeviceAuth::requireDevice();
        $body = Request::jsonBody();

        self::assertBodyDeviceId($body, (string) $device['id']);
        self::assertVersion($body);

        $raw = $body['connection_status'] ?? $body['status'] ?? null;
        $connectionStatus = Provisioning::normalizeConnectionStatus($raw);
        if ($connectionStatus === null) {
            Response::error(
                'invalid_body',
                'connection_status must be one of: ' . implode(', ', Provisioning::CONNECTION_STATUSES),
                400
            );
        }

        $now = self::nowMs();
        $pdo = Database::pdo();
        $upd = $pdo->prepare(
            'UPDATE devices
             SET connection_status = :connection_status,
                 connection_status_updated_at = :connection_status_updated_at,
                 last_seen_at = :last_seen_at,
                 updated_at = :updated_at
             WHERE id = :id'
        );
        $upd->execute([
            ':connection_status' => $connectionStatus,
            ':connection_status_updated_at' => $now,
            ':last_seen_at' => $now,
            ':updated_at' => $now,
            ':id' => $device['id'],
        ]);

        Activity::log('device.connection_status', null, (string) $device['id'], [
            'connection_status' => $connectionStatus,
        ]);

        Response::json([
            'ok' => true,
            'device_id' => $device['id'],
            'connection_status' => $connectionStatus,
            'connection_status_label' => Provisioning::connectionStatusLabel($connectionStatus),
            'server_ts' => $now,
        ]);
    }

    public static function cmd(): void
    {
        self::ensureDb();
        $device = DeviceAuth::requireDevice();

        $waitMs = Request::queryInt('wait_ms', 0);
        $limit = Request::queryInt('limit', 1);
        if ($limit < 1) {
            $limit = 1;
        }
        if ($limit > 10) {
            $limit = 10;
        }

        $maxWait = (int) Config::get('device_cmd_wait_ms_max', 25_000);
        if ($waitMs < 0) {
            $waitMs = 0;
        }
        if ($waitMs > $maxWait) {
            $waitMs = $maxWait;
        }

        // Keep under PHP max_execution_time with a small buffer.
        $maxExec = (int) ini_get('max_execution_time');
        if ($maxExec > 0) {
            $cap = max(0, ($maxExec * 1000) - 2000);
            if ($waitMs > $cap) {
                $waitMs = $cap;
            }
        }

        $deadline = self::nowMs() + $waitMs;
        $commands = [];

        do {
            $commands = self::dequeueCommands((string) $device['id'], $limit);
            if ($commands !== []) {
                break;
            }
            if ($waitMs <= 0 || self::nowMs() >= $deadline) {
                break;
            }
            usleep(250_000);
        } while (true);

        if ($commands === []) {
            Response::noContent();
        }

        Response::json([
            'v' => 1,
            'device_id' => $device['id'],
            'commands' => $commands,
        ]);
    }

    public static function cmdAck(): void
    {
        self::ensureDb();
        $device = DeviceAuth::requireDevice();
        $body = Request::jsonBody();

        self::assertBodyDeviceId($body, (string) $device['id']);
        self::assertVersion($body);

        $acks = $body['acks'] ?? null;
        if (!is_array($acks) || $acks === []) {
            Response::error('invalid_body', 'acks array is required', 400);
        }

        $now = self::nowMs();
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'UPDATE device_command_queue
             SET acked_at = :acked_at
             WHERE id = :id AND device_id = :device_id AND acked_at IS NULL'
        );

        $acked = 0;
        foreach ($acks as $ack) {
            if (!is_array($ack) || empty($ack['id']) || !is_string($ack['id'])) {
                continue;
            }
            if (!DeviceAuth::isUuid((string) $ack['id'])) {
                continue;
            }
            $result = isset($ack['result']) ? (string) $ack['result'] : 'ok';
            if (!in_array($result, ['ok', 'ignored', 'error'], true)) {
                $result = 'ok';
            }
            $stmt->execute([
                ':acked_at' => $now,
                ':id' => strtolower((string) $ack['id']),
                ':device_id' => $device['id'],
            ]);
            $acked += $stmt->rowCount();

            // Keep ack result in activity for operators (no secrets).
            if ($result === 'error') {
                $err = isset($ack['error']) ? substr((string) $ack['error'], 0, 200) : null;
                Activity::log('device.cmd_ack_error', null, (string) $device['id'], [
                    'cmd_id' => $ack['id'],
                    'error' => $err,
                ]);
            }
        }

        Response::json(['ok' => true, 'acked' => $acked]);
    }

    public static function lwt(): void
    {
        self::ensureDb();
        SchemaPatch::ensureConnectionStatus();
        $device = DeviceAuth::requireDevice();
        $body = Request::jsonBody();

        self::assertBodyDeviceId($body, (string) $device['id']);
        self::assertVersion($body);

        $reason = isset($body['reason']) ? substr(trim((string) $body['reason']), 0, 64) : null;
        if ($reason === '') {
            $reason = null;
        }

        $now = self::nowMs();
        $prevStatus = (string) $device['status'];
        $newStatus = $prevStatus;
        if (in_array($prevStatus, ['claimed', 'online', 'offline'], true)) {
            $newStatus = 'offline';
        }

        $pdo = Database::pdo();
        $upd = $pdo->prepare(
            'UPDATE devices
             SET status = :status,
                 connection_status = :connection_status,
                 connection_status_updated_at = :connection_status_updated_at,
                 last_seen_at = :last_seen_at,
                 updated_at = :updated_at
             WHERE id = :id'
        );
        $upd->execute([
            ':status' => $newStatus,
            ':connection_status' => 'not_connected',
            ':connection_status_updated_at' => $now,
            ':last_seen_at' => $now,
            ':updated_at' => $now,
            ':id' => $device['id'],
        ]);

        if ($newStatus === 'offline' && $prevStatus !== 'offline') {
            Activity::log('device.offline', null, (string) $device['id'], [
                'from' => $prevStatus,
                'via' => 'lwt',
                'reason' => $reason,
            ]);
        }

        Response::noContent();
    }

    /** @return list<array<string, mixed>> */
    private static function dequeueCommands(string $deviceId, int $limit): array
    {
        $pdo = Database::pdo();
        $now = self::nowMs();

        $pdo->beginTransaction();
        try {
            $sel = $pdo->prepare(
                'SELECT id, payload_json, created_at, expires_at
                 FROM device_command_queue
                 WHERE device_id = :device_id
                   AND delivered_at IS NULL
                   AND (expires_at IS NULL OR expires_at > :now)
                 ORDER BY created_at ASC
                 LIMIT ' . (int) $limit . '
                 FOR UPDATE'
            );
            $sel->execute([
                ':device_id' => $deviceId,
                ':now' => $now,
            ]);
            $rows = $sel->fetchAll(PDO::FETCH_ASSOC);

            // Expire stale undelivered rows so they are not stuck forever.
            $expire = $pdo->prepare(
                'UPDATE device_command_queue
                 SET delivered_at = :now
                 WHERE device_id = :device_id
                   AND delivered_at IS NULL
                   AND expires_at IS NOT NULL
                   AND expires_at <= :now2'
            );
            $expire->execute([
                ':now' => $now,
                ':device_id' => $deviceId,
                ':now2' => $now,
            ]);

            if ($rows === []) {
                $pdo->commit();
                return [];
            }

            $mark = $pdo->prepare(
                'UPDATE device_command_queue SET delivered_at = :delivered_at WHERE id = :id'
            );
            $out = [];
            foreach ($rows as $row) {
                $mark->execute([
                    ':delivered_at' => $now,
                    ':id' => $row['id'],
                ]);

                $payload = json_decode((string) $row['payload_json'], true);
                if (!is_array($payload)) {
                    $payload = [];
                }
                $op = isset($payload['op']) ? (string) $payload['op'] : 'set_levels';
                $inner = $payload['payload'] ?? $payload;
                if (isset($payload['op'])) {
                    $inner = $payload['payload'] ?? [];
                }
                if (!is_array($inner)) {
                    $inner = [];
                }

                $out[] = [
                    'id' => $row['id'],
                    'ts' => (int) $row['created_at'],
                    'expires_at' => $row['expires_at'] !== null ? (int) $row['expires_at'] : null,
                    'op' => $op,
                    'payload' => $inner,
                ];
            }

            $pdo->commit();
            return $out;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @param mixed $channels
     *  @return list<int>
     */
    private static function validateChannels(mixed $channels): array
    {
        if (!is_array($channels) || count($channels) !== self::CHANNEL_COUNT) {
            Response::error('invalid_channels', 'channels must be an array of length 16', 400);
        }
        $out = [];
        foreach ($channels as $i => $v) {
            if (!is_numeric($v)) {
                Response::error('invalid_channels', "channels[{$i}] must be an integer", 400);
            }
            $n = (int) $v;
            if ($n < 0 || $n > self::CHANNEL_MAX) {
                Response::error('invalid_channels', "channels[{$i}] must be 0..4095", 400);
            }
            $out[] = $n;
        }
        return $out;
    }

    /** @param array<string, mixed> $body */
    private static function assertBodyDeviceId(array $body, string $authDeviceId): void
    {
        if (!isset($body['device_id']) || !is_string($body['device_id'])) {
            Response::error('invalid_body', 'device_id is required', 400);
        }
        $id = strtolower(trim($body['device_id']));
        if (!DeviceAuth::isUuid($id)) {
            Response::error('invalid_device_id', 'device_id must be a UUID', 400);
        }
        if (!hash_equals($authDeviceId, $id)) {
            Response::error('forbidden', 'device_id does not match authenticated device', 403);
        }
    }

    /** @param array<string, mixed> $body */
    private static function assertVersion(array $body): void
    {
        if (!isset($body['v']) || (int) $body['v'] !== 1) {
            Response::error('invalid_body', 'v must be 1', 400);
        }
    }

    private static function nowMs(): int
    {
        return (int) round(microtime(true) * 1000);
    }

    private static function ensureDb(): void
    {
        try {
            Database::pdo();
        } catch (\Throwable) {
            Response::error('db_unavailable', 'Database is not configured or unreachable', 503);
        }
    }
}
