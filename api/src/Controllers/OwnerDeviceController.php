<?php
declare(strict_types=1);

namespace Lynx\Controllers;

use Lynx\Activity;
use Lynx\Auth\AuthService;
use Lynx\Auth\DeviceAuth;
use Lynx\ColourGroups;
use Lynx\Database;
use Lynx\DeviceAccess;
use Lynx\DevicePresence;
use Lynx\DeviceTypes;
use Lynx\Provisioning;
use Lynx\Request;
use Lynx\Response;
use Lynx\SchemaPatch;
use Lynx\Uuid;
use PDO;

/**
 * Session-auth owner/share endpoints: list my devices, read state, manage presets.
 * Commands stay on POST /api/devices/{id}/commands (AdminDeviceController).
 */
final class OwnerDeviceController
{
    private const DEFAULT_CHANNELS = [0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0];

    /** GET /api/devices — owned + shared (+ staff: all claimable devices) */
    public static function listMine(): void
    {
        self::ensureDb();
        SchemaPatch::ensureDeviceDisplayName();
        SchemaPatch::ensureDeviceType();
        SchemaPatch::ensureHomeLocations();
        SchemaPatch::ensureConnectionStatus();
        $auth = AuthService::requireUser(null, false);
        $pdo = Database::pdo();
        $userId = (string) $auth['user']['id'];
        $role = (string) $auth['user']['role'];
        $isStaff = in_array($role, ['administrator', 'operator'], true);

        if ($isStaff) {
            $stmt = $pdo->prepare(
                "SELECT d.id, d.serial, d.device_type, d.display_name, d.location_id, d.status,
                        d.connection_status, d.connection_status_updated_at,
                        d.owner_user_id, d.firmware_version,
                        d.last_seen_at, d.notes, d.hw_revision,
                        s.master_level, s.power_on, s.active_preset, s.fade_ms, s.updated_at AS state_updated_at,
                        CASE
                          WHEN d.owner_user_id = :uid THEN 'owner'
                          WHEN EXISTS (
                            SELECT 1 FROM device_shares sh
                            WHERE sh.device_id = d.id AND sh.user_id = :uid2
                              AND sh.revoked_at IS NULL
                          ) THEN 'shared'
                          ELSE 'staff'
                        END AS access
                 FROM devices d
                 LEFT JOIN device_state s ON s.device_id = d.id
                 WHERE d.status NOT IN ('retired')
                 ORDER BY d.serial ASC"
            );
            $stmt->execute([':uid' => $userId, ':uid2' => $userId]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } else {
            $stmt = $pdo->prepare(
                "SELECT d.id, d.serial, d.device_type, d.display_name, d.location_id, d.status,
                        d.connection_status, d.connection_status_updated_at,
                        d.owner_user_id, d.firmware_version,
                        d.last_seen_at, d.notes, d.hw_revision,
                        s.master_level, s.power_on, s.active_preset, s.fade_ms, s.updated_at AS state_updated_at,
                        CASE WHEN d.owner_user_id = :uid THEN 'owner' ELSE 'shared' END AS access
                 FROM devices d
                 LEFT JOIN device_state s ON s.device_id = d.id
                 WHERE d.status NOT IN ('retired', 'revoked', 'pre_provisioned')
                   AND (
                     d.owner_user_id = :uid2
                     OR EXISTS (
                       SELECT 1 FROM device_shares sh
                       WHERE sh.device_id = d.id AND sh.user_id = :uid3 AND sh.revoked_at IS NULL
                     )
                   )
                 ORDER BY d.serial ASC"
            );
            $stmt->execute([
                ':uid' => $userId,
                ':uid2' => $userId,
                ':uid3' => $userId,
            ]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }

        $pdoForPresence = $pdo;
        $devices = array_map(
            static fn (array $row): array => self::formatDeviceListRow($row, $pdoForPresence),
            $rows
        );
        Response::json(['devices' => $devices]);
    }

    /** GET /api/devices/{device_id}/state */
    public static function getState(): void
    {
        self::ensureDb();
        $deviceId = self::routeDeviceId();
        $ctx = DeviceAccess::requireControl($deviceId);
        $pdo = Database::pdo();
        $deviceType = DeviceTypes::normalizeOrDefault(
            isset($ctx['device']['device_type']) ? (string) $ctx['device']['device_type'] : null
        );

        $stmt = $pdo->prepare(
            'SELECT device_id, master_level, power_on, active_preset, fade_ms,
                    channels_json, channel_names_json, colour_groups_json, raw_state_json, updated_at
             FROM device_state WHERE device_id = :id LIMIT 1'
        );
        $stmt->execute([':id' => $deviceId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row === false) {
            $pair = DevicePresence::reconcilePair(
                $pdo,
                $deviceId,
                (string) $ctx['device']['status'],
                (string) ($ctx['device']['connection_status'] ?? 'not_connected'),
                $ctx['device']['last_seen_at'] ?? null
            );
            $conn = $pair['connection_status'];
            $payload = [
                'device_id' => $deviceId,
                'serial' => $ctx['device']['serial'],
                'device_type' => $deviceType,
                'status' => $pair['status'],
                'connection_status' => $conn,
                'connection_status_label' => Provisioning::connectionStatusLabel($conn),
                'access' => $ctx['access'],
                'state' => [
                    'master' => 100,
                    'power_on' => false,
                    'active_preset' => null,
                    'fade_ms' => 1000,
                    'channels' => self::DEFAULT_CHANNELS,
                    'channel_names' => null,
                    'colour_groups' => [],
                    'updated_at' => null,
                ],
            ];
            // Non-LED products (PoolMan, future garden/pool controllers) expose raw_state.
            if (DeviceTypes::exposesRawState($deviceType)) {
                $payload['raw_state'] = null;
            }
            Response::json($payload);
        }

        $pair = DevicePresence::reconcilePair(
            $pdo,
            $deviceId,
            (string) $ctx['device']['status'],
            (string) ($ctx['device']['connection_status'] ?? 'not_connected'),
            $ctx['device']['last_seen_at'] ?? null
        );
        $conn = $pair['connection_status'];
        $payload = [
            'device_id' => $deviceId,
            'serial' => $ctx['device']['serial'],
            'device_type' => $deviceType,
            'display_name' => $ctx['device']['display_name'] ?? null,
            'status' => $pair['status'],
            'connection_status' => $conn,
            'connection_status_label' => Provisioning::connectionStatusLabel($conn),
            'connection_status_updated_at' => isset($ctx['device']['connection_status_updated_at'])
                && $ctx['device']['connection_status_updated_at'] !== null
                ? (int) $ctx['device']['connection_status_updated_at']
                : null,
            'access' => $ctx['access'],
            'firmware_version' => $ctx['device']['firmware_version'],
            'last_seen_at' => $ctx['device']['last_seen_at'] !== null
                ? (int) $ctx['device']['last_seen_at']
                : null,
            'state' => self::formatState($row),
        ];
        if (DeviceTypes::exposesRawState($deviceType)) {
            $payload['raw_state'] = self::decodeRawState($row['raw_state_json'] ?? null);
        }
        Response::json($payload);
    }

    /** GET /api/devices/{device_id}/presets — OFF + slots 1..12 */
    public static function listPresets(): void
    {
        self::ensureDb();
        $deviceId = self::routeDeviceId();
        $ctx = DeviceAccess::requireControl($deviceId);
        $pdo = Database::pdo();

        $fade = 1000;
        $active = null;
        $powerOn = false;
        $st = $pdo->prepare(
            'SELECT fade_ms, active_preset, power_on FROM device_state WHERE device_id = :id LIMIT 1'
        );
        $st->execute([':id' => $deviceId]);
        $stateRow = $st->fetch(PDO::FETCH_ASSOC);
        if ($stateRow !== false) {
            $fade = (int) $stateRow['fade_ms'];
            $active = $stateRow['active_preset'] !== null ? (int) $stateRow['active_preset'] : null;
            $powerOn = (bool) (int) $stateRow['power_on'];
        }

        $stmt = $pdo->prepare(
            'SELECT id, slot, name, channels_json, master_level, updated_at
             FROM device_presets WHERE device_id = :id ORDER BY slot ASC'
        );
        $stmt->execute([':id' => $deviceId]);
        $bySlot = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $bySlot[(int) $row['slot']] = $row;
        }

        $presets = [];
        for ($slot = 1; $slot <= 12; $slot++) {
            if (isset($bySlot[$slot])) {
                $presets[] = self::formatPreset($bySlot[$slot]);
            } else {
                $presets[] = [
                    'slot' => $slot,
                    'name' => 'Preset ' . $slot,
                    'channels' => self::DEFAULT_CHANNELS,
                    'master' => null,
                    'updated_at' => null,
                    'exists' => false,
                ];
            }
        }

        Response::json([
            'device_id' => $deviceId,
            'serial' => $ctx['device']['serial'],
            'access' => $ctx['access'],
            'fade_ms' => $fade,
            'power_on' => $powerOn,
            'active_preset' => $active,
            'off' => [
                'label' => 'OFF',
                'power_on' => false,
            ],
            'presets' => $presets,
        ]);
    }

    /**
     * PUT /api/devices/{device_id}/presets/{slot}
     * Save named preset snapshot (does not enqueue recall).
     */
    public static function savePreset(): void
    {
        self::ensureDb();
        $deviceId = self::routeDeviceId();
        $slot = self::routeSlot();
        $ctx = DeviceAccess::requireControl($deviceId);
        $body = Request::jsonBody();

        $name = isset($body['name']) ? trim((string) $body['name']) : '';
        if ($name === '') {
            $name = 'Preset ' . $slot;
        }
        if (strlen($name) > 128) {
            Response::error('invalid_body', 'name must be 128 characters or fewer', 400);
        }

        $channels = $body['channels'] ?? null;
        if (!is_array($channels) || count($channels) !== 16) {
            Response::error('invalid_body', 'channels must be an array of 16 ints (0..4095)', 400);
        }
        $normalized = [];
        foreach ($channels as $ch) {
            if (!is_int($ch) && !is_numeric($ch)) {
                Response::error('invalid_body', 'channels must be integers', 400);
            }
            $v = (int) $ch;
            if ($v < 0 || $v > 4095) {
                Response::error('invalid_body', 'each channel must be 0..4095', 400);
            }
            $normalized[] = $v;
        }

        $master = null;
        if (array_key_exists('master', $body) && $body['master'] !== null) {
            if (!is_int($body['master']) && !is_numeric($body['master'])) {
                Response::error('invalid_body', 'master must be 0..100 or null', 400);
            }
            $master = (int) $body['master'];
            if ($master < 0 || $master > 100) {
                Response::error('invalid_body', 'master must be 0..100 or null', 400);
            }
        }

        $pdo = Database::pdo();
        $now = self::nowMs();
        $existing = $pdo->prepare(
            'SELECT id FROM device_presets WHERE device_id = :device_id AND slot = :slot LIMIT 1'
        );
        $existing->execute([':device_id' => $deviceId, ':slot' => $slot]);
        $existingId = $existing->fetchColumn();

        if ($existingId) {
            $upd = $pdo->prepare(
                'UPDATE device_presets
                 SET name = :name, channels_json = :channels_json, master_level = :master_level,
                     updated_at = :updated_at
                 WHERE id = :id'
            );
            $upd->execute([
                ':name' => $name,
                ':channels_json' => json_encode($normalized, JSON_UNESCAPED_SLASHES),
                ':master_level' => $master,
                ':updated_at' => $now,
                ':id' => $existingId,
            ]);
            $presetId = (string) $existingId;
        } else {
            $presetId = Uuid::v4();
            $ins = $pdo->prepare(
                'INSERT INTO device_presets
                    (id, device_id, slot, name, channels_json, master_level, updated_at)
                 VALUES
                    (:id, :device_id, :slot, :name, :channels_json, :master_level, :updated_at)'
            );
            $ins->execute([
                ':id' => $presetId,
                ':device_id' => $deviceId,
                ':slot' => $slot,
                ':name' => $name,
                ':channels_json' => json_encode($normalized, JSON_UNESCAPED_SLASHES),
                ':master_level' => $master,
                ':updated_at' => $now,
            ]);
        }

        Activity::log('device.preset_saved', $ctx['auth']['user']['id'], $deviceId, [
            'slot' => $slot,
            'name' => $name,
        ]);

        Response::json([
            'ok' => true,
            'preset' => [
                'id' => $presetId,
                'slot' => $slot,
                'name' => $name,
                'channels' => $normalized,
                'master' => $master,
                'updated_at' => $now,
                'exists' => true,
            ],
        ]);
    }

    /**
     * PATCH /api/devices/{device_id}/fade
     * Persist default fade_ms in device_state and enqueue set_fade for the device.
     */
    public static function setFade(): void
    {
        self::ensureDb();
        $deviceId = self::routeDeviceId();
        $ctx = DeviceAccess::requireControl($deviceId);

        if (in_array((string) $ctx['device']['status'], ['revoked', 'retired', 'pre_provisioned'], true)) {
            Response::error(
                'conflict',
                'Device cannot accept commands in status ' . $ctx['device']['status'],
                409
            );
        }

        $body = Request::jsonBody();
        if (!array_key_exists('fade_ms', $body) || (!is_int($body['fade_ms']) && !is_numeric($body['fade_ms']))) {
            Response::error('invalid_body', 'fade_ms (>= 0) is required', 400);
        }
        $fadeMs = (int) $body['fade_ms'];
        if ($fadeMs < 0) {
            Response::error('invalid_body', 'fade_ms must be >= 0', 400);
        }
        if ($fadeMs > 120_000) {
            Response::error('invalid_body', 'fade_ms must be <= 120000', 400);
        }

        $pdo = Database::pdo();
        $now = self::nowMs();

        $upd = $pdo->prepare(
            'INSERT INTO device_state
                (device_id, master_level, power_on, active_preset, fade_ms,
                 channels_json, channel_names_json, colour_groups_json, raw_state_json, updated_at)
             VALUES
                (:device_id, 100, 0, NULL, :fade_ms,
                 :channels_json, NULL, :colour_groups_json, NULL, :updated_at)
             ON DUPLICATE KEY UPDATE
                fade_ms = VALUES(fade_ms),
                updated_at = VALUES(updated_at)'
        );
        $upd->execute([
            ':device_id' => $deviceId,
            ':fade_ms' => $fadeMs,
            ':channels_json' => json_encode(self::DEFAULT_CHANNELS, JSON_UNESCAPED_SLASHES),
            ':colour_groups_json' => '[]',
            ':updated_at' => $now,
        ]);

        $cmdId = Uuid::v4();
        $ttlMs = 60_000;
        $payloadJson = json_encode([
            'op' => 'set_fade',
            'payload' => ['fade_ms' => $fadeMs],
        ], JSON_UNESCAPED_SLASHES);
        $ins = $pdo->prepare(
            'INSERT INTO device_command_queue
                (id, device_id, payload_json, created_at, expires_at, delivered_at, acked_at)
             VALUES
                (:id, :device_id, :payload_json, :created_at, :expires_at, NULL, NULL)'
        );
        $ins->execute([
            ':id' => $cmdId,
            ':device_id' => $deviceId,
            ':payload_json' => $payloadJson,
            ':created_at' => $now,
            ':expires_at' => $now + $ttlMs,
        ]);

        Activity::log('device.cmd_enqueued', $ctx['auth']['user']['id'], $deviceId, [
            'cmd_id' => $cmdId,
            'op' => 'set_fade',
            'fade_ms' => $fadeMs,
        ]);

        Response::json([
            'ok' => true,
            'fade_ms' => $fadeMs,
            'command' => [
                'id' => $cmdId,
                'device_id' => $deviceId,
                'op' => 'set_fade',
                'created_at' => $now,
                'expires_at' => $now + $ttlMs,
            ],
        ]);
    }

    /**
     * PATCH /api/devices/{device_id}/channel-names
     * Persist channel_names_json (16 labels) for Settings / Levels.
     */
    public static function setChannelNames(): void
    {
        self::ensureDb();
        $deviceId = self::routeDeviceId();
        $ctx = DeviceAccess::requireControl($deviceId);
        $body = Request::jsonBody();

        $names = $body['channel_names'] ?? null;
        if (!is_array($names) || count($names) !== 16) {
            Response::error('invalid_body', 'channel_names must be an array of 16 strings', 400);
        }
        $normalized = [];
        foreach ($names as $i => $name) {
            if ($name === null) {
                $normalized[] = 'Ch ' . $i;
                continue;
            }
            if (!is_string($name) && !is_numeric($name)) {
                Response::error('invalid_body', "channel_names[{$i}] must be a string", 400);
            }
            $label = trim((string) $name);
            if ($label === '') {
                $label = 'Ch ' . $i;
            }
            if (strlen($label) > 64) {
                Response::error('invalid_body', "channel_names[{$i}] must be 64 characters or fewer", 400);
            }
            $normalized[] = $label;
        }

        $pdo = Database::pdo();
        $now = self::nowMs();
        $upd = $pdo->prepare(
            'INSERT INTO device_state
                (device_id, master_level, power_on, active_preset, fade_ms,
                 channels_json, channel_names_json, colour_groups_json, raw_state_json, updated_at)
             VALUES
                (:device_id, 100, 0, NULL, 1000,
                 :channels_json, :channel_names_json, :colour_groups_json, NULL, :updated_at)
             ON DUPLICATE KEY UPDATE
                channel_names_json = VALUES(channel_names_json),
                updated_at = VALUES(updated_at)'
        );
        $upd->execute([
            ':device_id' => $deviceId,
            ':channels_json' => json_encode(self::DEFAULT_CHANNELS, JSON_UNESCAPED_SLASHES),
            ':channel_names_json' => json_encode($normalized, JSON_UNESCAPED_SLASHES),
            ':colour_groups_json' => '[]',
            ':updated_at' => $now,
        ]);

        Activity::log('device.channel_names_updated', $ctx['auth']['user']['id'], $deviceId, [
            'count' => 16,
        ]);

        Response::json([
            'ok' => true,
            'device_id' => $deviceId,
            'channel_names' => $normalized,
            'updated_at' => $now,
        ]);
    }

    /**
     * PUT /api/devices/{device_id}/colour-groups
     * Replace RGB/RGBW group definitions (Settings). Does not enqueue cycle cmds
     * unless a group's mode is cycle (then enqueues set_colour_cycle per cycling group).
     */
    public static function putColourGroups(): void
    {
        self::ensureDb();
        $deviceId = self::routeDeviceId();
        $ctx = DeviceAccess::requireControl($deviceId);
        $body = Request::jsonBody();

        $rawGroups = $body['colour_groups'] ?? $body['groups'] ?? null;
        // Allow keeping previously saved palette while configuring static groups in Settings.
        $groups = ColourGroups::normalizeList($rawGroups, true);

        $pdo = Database::pdo();
        $now = self::nowMs();
        ColourGroups::saveForDevice($pdo, $deviceId, $groups, $now);

        $commands = [];
        if (!in_array((string) $ctx['device']['status'], ['revoked', 'retired', 'pre_provisioned'], true)) {
            foreach ($groups as $g) {
                $cmdId = Uuid::v4();
                $payload = [
                    'group_id' => $g['id'],
                    'kind' => $g['kind'],
                    'channels' => $g['channels'],
                    'mode' => $g['mode'],
                ];
                if ($g['mode'] === 'cycle') {
                    $payload['period_ms'] = $g['period_ms'];
                    $payload['palette'] = $g['palette'];
                }
                $payloadJson = json_encode([
                    'op' => 'set_colour_cycle',
                    'payload' => $payload,
                ], JSON_UNESCAPED_SLASHES);
                $ins = $pdo->prepare(
                    'INSERT INTO device_command_queue
                        (id, device_id, payload_json, created_at, expires_at, delivered_at, acked_at)
                     VALUES
                        (:id, :device_id, :payload_json, :created_at, :expires_at, NULL, NULL)'
                );
                $ins->execute([
                    ':id' => $cmdId,
                    ':device_id' => $deviceId,
                    ':payload_json' => $payloadJson,
                    ':created_at' => $now,
                    ':expires_at' => $now + 60_000,
                ]);
                $commands[] = [
                    'id' => $cmdId,
                    'op' => 'set_colour_cycle',
                    'group_id' => $g['id'],
                    'mode' => $g['mode'],
                ];
            }
        }

        Activity::log('device.colour_groups_updated', $ctx['auth']['user']['id'], $deviceId, [
            'count' => count($groups),
            'commands' => count($commands),
        ]);

        Response::json([
            'ok' => true,
            'device_id' => $deviceId,
            'colour_groups' => $groups,
            'updated_at' => $now,
            'commands' => $commands,
        ]);
    }

    /**
     * POST /api/devices/{device_id}/colour-cycle
     * Start/stop cycle on one group: persist colour_groups_json + enqueue set_colour_cycle.
     * Body: { group_id, mode: static|cycle, period_ms?, palette? }
     */
    public static function setColourCycle(): void
    {
        self::ensureDb();
        $deviceId = self::routeDeviceId();
        $ctx = DeviceAccess::requireControl($deviceId);

        if (in_array((string) $ctx['device']['status'], ['revoked', 'retired', 'pre_provisioned'], true)) {
            Response::error(
                'conflict',
                'Device cannot accept commands in status ' . $ctx['device']['status'],
                409
            );
        }

        $body = Request::jsonBody();
        $pdo = Database::pdo();
        $existing = ColourGroups::loadForDevice($pdo, $deviceId);
        $groups = ColourGroups::applyCyclePayload($existing, $body);
        $now = self::nowMs();
        ColourGroups::saveForDevice($pdo, $deviceId, $groups, $now);

        $target = null;
        foreach ($groups as $g) {
            if ((string) $g['id'] === trim((string) ($body['group_id'] ?? ''))) {
                $target = $g;
                break;
            }
        }

        $payload = [
            'group_id' => $target['id'],
            'kind' => $target['kind'],
            'channels' => $target['channels'],
            'mode' => $target['mode'],
        ];
        if ($target['mode'] === 'cycle') {
            $payload['period_ms'] = $target['period_ms'];
            $payload['palette'] = $target['palette'];
        }

        $cmdId = Uuid::v4();
        $payloadJson = json_encode([
            'op' => 'set_colour_cycle',
            'payload' => $payload,
        ], JSON_UNESCAPED_SLASHES);
        $ins = $pdo->prepare(
            'INSERT INTO device_command_queue
                (id, device_id, payload_json, created_at, expires_at, delivered_at, acked_at)
             VALUES
                (:id, :device_id, :payload_json, :created_at, :expires_at, NULL, NULL)'
        );
        $ins->execute([
            ':id' => $cmdId,
            ':device_id' => $deviceId,
            ':payload_json' => $payloadJson,
            ':created_at' => $now,
            ':expires_at' => $now + 60_000,
        ]);

        Activity::log('device.cmd_enqueued', $ctx['auth']['user']['id'], $deviceId, [
            'cmd_id' => $cmdId,
            'op' => 'set_colour_cycle',
            'group_id' => $payload['group_id'],
            'mode' => $payload['mode'],
        ]);

        Response::json([
            'ok' => true,
            'device_id' => $deviceId,
            'colour_groups' => $groups,
            'command' => [
                'id' => $cmdId,
                'device_id' => $deviceId,
                'op' => 'set_colour_cycle',
                'created_at' => $now,
                'expires_at' => $now + 60_000,
            ],
        ], 201);
    }

    /**
     * PATCH /api/devices/{device_id}
     * Owner rename (display_name) and/or location_id assignment. Does not change serial.
     */
    public static function patchDevice(): void
    {
        self::ensureDb();
        SchemaPatch::ensureDeviceDisplayName();
        SchemaPatch::ensureHomeLocations();
        $deviceId = self::routeDeviceId();
        $ctx = DeviceAccess::requireOwnerOrAdmin($deviceId);
        $body = Request::jsonBody();

        $hasName = array_key_exists('display_name', $body);
        $hasLocation = array_key_exists('location_id', $body);
        if (!$hasName && !$hasLocation) {
            Response::error('invalid_body', 'display_name and/or location_id is required', 400);
        }

        $pdo = Database::pdo();
        $sets = [];
        $params = [':id' => $deviceId];
        $displayName = $ctx['device']['display_name'] ?? null;
        $locationId = $ctx['device']['location_id'] ?? null;

        if ($hasName) {
            $name = $body['display_name'];
            if ($name !== null && !is_string($name)) {
                Response::error('invalid_body', 'display_name must be a string or null', 400);
            }
            $displayName = $name === null ? null : trim($name);
            if ($displayName === '') {
                $displayName = null;
            }
            if ($displayName !== null && strlen($displayName) > 128) {
                Response::error('invalid_body', 'display_name must be 128 characters or fewer', 400);
            }
            $sets[] = 'display_name = :display_name';
            $params[':display_name'] = $displayName;
        }

        if ($hasLocation) {
            $loc = $body['location_id'];
            if ($loc !== null && !is_string($loc)) {
                Response::error('invalid_body', 'location_id must be a UUID string or null', 400);
            }
            if ($loc === null || trim((string) $loc) === '') {
                $locationId = null;
            } else {
                $locationId = strtolower(trim((string) $loc));
                if (!preg_match('/^[0-9a-f-]{36}$/', $locationId)) {
                    Response::error('invalid_body', 'location_id must be a UUID or null', 400);
                }
                $ownerId = (string) ($ctx['device']['owner_user_id'] ?? $ctx['auth']['user']['id']);
                $check = $pdo->prepare(
                    'SELECT id FROM home_locations WHERE id = :id AND user_id = :user_id LIMIT 1'
                );
                $check->execute([
                    ':id' => $locationId,
                    ':user_id' => $ownerId,
                ]);
                if ($check->fetchColumn() === false) {
                    Response::error('not_found', 'Location not found for this home', 404);
                }
            }
            $sets[] = 'location_id = :location_id';
            $params[':location_id'] = $locationId;
        }

        $now = self::nowMs();
        $sets[] = 'updated_at = :updated_at';
        $params[':updated_at'] = $now;
        $sql = 'UPDATE devices SET ' . implode(', ', $sets) . ' WHERE id = :id';
        $upd = $pdo->prepare($sql);
        $upd->execute($params);

        if ($hasName) {
            Activity::log('device.renamed', $ctx['auth']['user']['id'], $deviceId, [
                'display_name' => $displayName,
            ]);
        }
        if ($hasLocation) {
            Activity::log('device.location_assigned', $ctx['auth']['user']['id'], $deviceId, [
                'location_id' => $locationId,
            ]);
        }

        Response::json([
            'ok' => true,
            'device_id' => $deviceId,
            'serial' => $ctx['device']['serial'],
            'display_name' => $hasName ? $displayName : ($ctx['device']['display_name'] ?? null),
            'location_id' => $hasLocation ? $locationId : ($ctx['device']['location_id'] ?? null),
        ]);
    }

    /** @param array<string, mixed> $row */
    private static function formatDeviceListRow(array $row, ?PDO $pdo = null): array
    {
        $statusRaw = (string) $row['status'];
        $connRaw = (string) ($row['connection_status'] ?? 'not_connected');
        if ($pdo !== null) {
            $pair = DevicePresence::reconcilePair(
                $pdo,
                (string) $row['id'],
                $statusRaw,
                $connRaw,
                $row['last_seen_at'] ?? null
            );
        } else {
            $pair = DevicePresence::effectivePair(
                $statusRaw,
                $connRaw,
                $row['last_seen_at'] ?? null
            );
        }
        $conn = $pair['connection_status'];

        return [
            'id' => strtolower((string) $row['id']),
            'serial' => $row['serial'],
            'device_type' => $row['device_type'] ?? DeviceTypes::DEFAULT,
            'display_name' => $row['display_name'] ?? null,
            'location_id' => isset($row['location_id']) && $row['location_id'] !== null
                ? strtolower((string) $row['location_id'])
                : null,
            'status' => $pair['status'],
            'connection_status' => $conn,
            'connection_status_label' => Provisioning::connectionStatusLabel($conn),
            'connection_status_updated_at' => isset($row['connection_status_updated_at'])
                && $row['connection_status_updated_at'] !== null
                ? (int) $row['connection_status_updated_at']
                : null,
            'access' => $row['access'],
            'firmware_version' => $row['firmware_version'],
            'last_seen_at' => $row['last_seen_at'] !== null ? (int) $row['last_seen_at'] : null,
            'notes' => $row['notes'],
            'hw_revision' => $row['hw_revision'],
            'state' => [
                'master' => isset($row['master_level']) ? (int) $row['master_level'] : 100,
                'power_on' => isset($row['power_on']) ? (bool) (int) $row['power_on'] : false,
                'active_preset' => $row['active_preset'] !== null ? (int) $row['active_preset'] : null,
                'fade_ms' => isset($row['fade_ms']) ? (int) $row['fade_ms'] : 1000,
                'updated_at' => $row['state_updated_at'] !== null ? (int) $row['state_updated_at'] : null,
            ],
        ];
    }

    /** @param array<string, mixed> $row */
    private static function formatState(array $row): array
    {
        $channels = json_decode((string) $row['channels_json'], true);
        if (!is_array($channels) || count($channels) !== 16) {
            $channels = self::DEFAULT_CHANNELS;
        } else {
            $channels = array_map(static fn ($v) => (int) $v, $channels);
        }

        $names = null;
        if ($row['channel_names_json'] !== null) {
            $decoded = json_decode((string) $row['channel_names_json'], true);
            if (is_array($decoded)) {
                $names = $decoded;
            }
        }

        $groups = [];
        if ($row['colour_groups_json'] !== null) {
            $decoded = json_decode((string) $row['colour_groups_json'], true);
            if (is_array($decoded)) {
                $groups = $decoded;
            }
        }

        return [
            'master' => (int) $row['master_level'],
            'power_on' => (bool) (int) $row['power_on'],
            'active_preset' => $row['active_preset'] !== null ? (int) $row['active_preset'] : null,
            'fade_ms' => (int) $row['fade_ms'],
            'channels' => $channels,
            'channel_names' => $names,
            'colour_groups' => $groups,
            'updated_at' => (int) $row['updated_at'],
        ];
    }

    /**
     * Decode stored device POST body for PoolMan clients (temps, pump/solar modes).
     * LED GET …/state omits this field so the LED shape stays unchanged.
     *
     * @return array<string, mixed>|null
     */
    private static function decodeRawState(mixed $rawStateJson): ?array
    {
        if ($rawStateJson === null || $rawStateJson === '') {
            return null;
        }
        $decoded = json_decode((string) $rawStateJson, true);
        return is_array($decoded) ? $decoded : null;
    }

    /** @param array<string, mixed> $row */
    private static function formatPreset(array $row): array
    {
        $channels = json_decode((string) $row['channels_json'], true);
        if (!is_array($channels) || count($channels) !== 16) {
            $channels = self::DEFAULT_CHANNELS;
        } else {
            $channels = array_map(static fn ($v) => (int) $v, $channels);
        }

        return [
            'id' => $row['id'] ?? null,
            'slot' => (int) $row['slot'],
            'name' => (string) $row['name'],
            'channels' => $channels,
            'master' => $row['master_level'] !== null ? (int) $row['master_level'] : null,
            'updated_at' => isset($row['updated_at']) ? (int) $row['updated_at'] : null,
            'exists' => true,
        ];
    }

    private static function routeDeviceId(): string
    {
        $id = Request::routeParam('device_id');
        if ($id === null || !DeviceAuth::isUuid($id)) {
            Response::error('invalid_device_id', 'device_id path must be a UUID', 400);
        }
        return strtolower($id);
    }

    private static function routeSlot(): int
    {
        $raw = Request::routeParam('slot');
        if ($raw === null || !ctype_digit($raw)) {
            Response::error('invalid_slot', 'slot must be 1..12', 400);
        }
        $slot = (int) $raw;
        if ($slot < 1 || $slot > 12) {
            Response::error('invalid_slot', 'slot must be 1..12', 400);
        }
        return $slot;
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
