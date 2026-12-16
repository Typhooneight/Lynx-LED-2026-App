<?php
declare(strict_types=1);

namespace Lynx\Controllers;

use Lynx\Activity;
use Lynx\Auth\AuthService;
use Lynx\Auth\DeviceAuth;
use Lynx\ColourGroups;
use Lynx\Config;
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
 * Admin/operator: USB pre-provision register, unregister, claim QR re-issue,
 * issue device token (smoke), and enqueue MQTT-style cmds.
 */
final class AdminDeviceController
{
    private const CLAIM_TTL_MS = 72 * 60 * 60 * 1000;
    private const SERIAL_RE = '/^[A-Z0-9][A-Z0-9\-]{5,31}$/';

    /** GET /api/admin/devices — inventory (optional ?device_type=) */
    public static function inventory(): void
    {
        self::ensureDb();
        SchemaPatch::ensureDeviceDisplayName();
        SchemaPatch::ensureDeviceType();
        SchemaPatch::ensureConnectionStatus();
        AuthService::requireUser(['administrator', 'operator']);
        $pdo = Database::pdo();

        $typeFilter = isset($_GET['device_type']) ? DeviceTypes::normalize((string) $_GET['device_type']) : '';
        if ($typeFilter !== '' && !DeviceTypes::isKnown($typeFilter)) {
            Response::error(
                'invalid_device_type',
                'device_type must be one of: ' . implode(', ', DeviceTypes::known()),
                400
            );
        }

        $sql = "SELECT d.id, d.serial, d.device_type, d.display_name, d.status, d.connection_status,
                       d.connection_status_updated_at, d.owner_user_id, d.firmware_version,
                       d.last_seen_at, d.claimed_at, d.created_at, d.hw_revision, d.notes,
                       u.email AS owner_email, u.display_name AS owner_display_name
                FROM devices d
                LEFT JOIN users u ON u.id = d.owner_user_id
                WHERE d.status <> 'retired'";
        $params = [];
        if ($typeFilter !== '') {
            $sql .= ' AND d.device_type = :device_type';
            $params[':device_type'] = $typeFilter;
        }
        $sql .= ' ORDER BY d.created_at DESC LIMIT 500';

        $stmt = $params === []
            ? $pdo->query($sql)
            : $pdo->prepare($sql);
        if ($stmt === false) {
            Response::json([
                'devices' => [],
                'device_types' => DeviceTypes::catalog(),
                'filter' => ['device_type' => $typeFilter !== '' ? $typeFilter : null],
                'connection_statuses' => Provisioning::CONNECTION_STATUS_LABELS,
            ]);
        }
        if ($params !== []) {
            $stmt->execute($params);
        }
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $devices = [];
        foreach ($rows as $row) {
            $dtype = (string) ($row['device_type'] ?? DeviceTypes::DEFAULT);
            $pair = DevicePresence::reconcilePair(
                $pdo,
                (string) $row['id'],
                (string) $row['status'],
                (string) ($row['connection_status'] ?? 'not_connected'),
                $row['last_seen_at'] ?? null
            );
            $conn = $pair['connection_status'];
            $devices[] = [
                'id' => strtolower((string) $row['id']),
                'serial' => $row['serial'],
                'device_type' => $dtype,
                'device_type_label' => DeviceTypes::productLabel($dtype),
                'display_name' => $row['display_name'],
                'status' => $pair['status'],
                'connection_status' => $conn,
                'connection_status_label' => Provisioning::connectionStatusLabel($conn),
                'connection_status_updated_at' => $row['connection_status_updated_at'] !== null
                    ? (int) $row['connection_status_updated_at']
                    : null,
                'owner_user_id' => $row['owner_user_id'],
                'owner_email' => $row['owner_email'],
                'owner_display_name' => $row['owner_display_name'],
                'firmware_version' => $row['firmware_version'],
                'last_seen_at' => $row['last_seen_at'] !== null ? (int) $row['last_seen_at'] : null,
                'claimed_at' => $row['claimed_at'] !== null ? (int) $row['claimed_at'] : null,
                'created_at' => (int) $row['created_at'],
                'hw_revision' => $row['hw_revision'],
                'notes' => $row['notes'],
            ];
        }

        Response::json([
            'devices' => $devices,
            'device_types' => DeviceTypes::catalog(),
            'filter' => ['device_type' => $typeFilter !== '' ? $typeFilter : null],
            'connection_statuses' => Provisioning::CONNECTION_STATUS_LABELS,
        ]);
    }

    /** POST /api/admin/devices/register — Administrator | Operator */
    public static function register(): void
    {
        self::ensureDb();
        SchemaPatch::ensureDeviceDisplayName();
        SchemaPatch::ensureDeviceType();
        SchemaPatch::ensureConnectionStatus();
        $auth = AuthService::requireUser(['administrator', 'operator']);
        $body = Request::jsonBody();

        $deviceType = DeviceTypes::normalizeOrDefault(
            isset($body['device_type']) ? (string) $body['device_type'] : null
        );
        if (!DeviceTypes::isKnown($deviceType)) {
            Response::error(
                'invalid_device_type',
                'device_type must be one of: ' . implode(', ', DeviceTypes::known()),
                400
            );
        }

        $serial = isset($body['serial']) ? strtoupper(trim((string) $body['serial'])) : '';
        if ($serial === '') {
            $serial = self::generateSerial($deviceType);
        }
        if (!preg_match(self::SERIAL_RE, $serial)) {
            Response::error('invalid_serial', 'serial must match ^[A-Z0-9][A-Z0-9\\-]{5,31}$', 400);
        }

        $notes = isset($body['notes']) ? trim((string) $body['notes']) : null;
        if ($notes === '') {
            $notes = null;
        }
        $hw = isset($body['hw_revision']) ? trim((string) $body['hw_revision']) : null;
        if ($hw === '') {
            $hw = null;
        }

        $displayName = null;
        if (isset($body['display_name']) && is_string($body['display_name'])) {
            $displayName = trim($body['display_name']);
            if ($displayName === '') {
                $displayName = null;
            }
            if ($displayName !== null && strlen($displayName) > 128) {
                Response::error('invalid_body', 'display_name must be 128 characters or fewer', 400);
            }
        }
        // Default: clear product label + hyphen + last4 serial (e.g. Lynx PoolMan-A3F2).
        if ($displayName === null) {
            $displayName = Provisioning::defaultDisplayName($deviceType, $serial);
        }

        $pdo = Database::pdo();
        $check = $pdo->prepare('SELECT id FROM devices WHERE serial = :serial LIMIT 1');
        $check->execute([':serial' => $serial]);
        if ($check->fetchColumn()) {
            Response::error('serial_taken', 'Serial already registered', 409);
        }

        $now = self::nowMs();
        $deviceId = Uuid::v4();
        // 16-byte secret (~22 chars) keeps TFT claim QR modules large enough to scan.
        $claimSecret = DeviceAuth::mintSecret(16);
        $claimExpires = $now + self::CLAIM_TTL_MS;
        $qrPayload = Provisioning::claimQrPayload($deviceId, $claimSecret);
        $qrObject = Provisioning::claimQrObject($deviceId, $claimSecret);

        $stmt = $pdo->prepare(
            'INSERT INTO devices
                (id, serial, device_type, display_name, hw_revision, status, connection_status,
                 owner_user_id, device_token_hash, claim_secret_hash, claim_expires_at, claim_used_at,
                 notes, firmware_version, last_seen_at, claimed_at, created_at, updated_at,
                 created_by_user_id)
             VALUES
                (:id, :serial, :device_type, :display_name, :hw_revision, :status, :connection_status,
                 NULL, NULL, :claim_secret_hash, :claim_expires_at, NULL,
                 :notes, NULL, NULL, NULL, :created_at, :updated_at, :created_by_user_id)'
        );
        $stmt->execute([
            ':id' => $deviceId,
            ':serial' => $serial,
            ':device_type' => $deviceType,
            ':display_name' => $displayName,
            ':hw_revision' => $hw,
            ':status' => 'pre_provisioned',
            ':connection_status' => 'not_connected',
            ':claim_secret_hash' => DeviceAuth::hashToken($claimSecret),
            ':claim_expires_at' => $claimExpires,
            ':notes' => $notes,
            ':created_at' => $now,
            ':updated_at' => $now,
            ':created_by_user_id' => $auth['user']['id'],
        ]);

        // Default empty state row so SPA/inventory can read immediately.
        $emptyChannels = array_fill(0, 16, 0);
        $state = $pdo->prepare(
            'INSERT INTO device_state
                (device_id, master_level, power_on, active_preset, fade_ms,
                 channels_json, channel_names_json, colour_groups_json, raw_state_json, updated_at)
             VALUES
                (:device_id, 100, 0, NULL, 1000,
                 :channels_json, NULL, :colour_groups_json, NULL, :updated_at)'
        );
        $state->execute([
            ':device_id' => $deviceId,
            ':channels_json' => json_encode($emptyChannels, JSON_UNESCAPED_SLASHES),
            ':colour_groups_json' => '[]',
            ':updated_at' => $now,
        ]);

        Activity::log('device.registered', $auth['user']['id'], $deviceId, [
            'serial' => $serial,
            'device_type' => $deviceType,
            'display_name' => $displayName,
        ]);

        $appBase = rtrim((string) Config::get('app_base', 'https://www.typhooneight.com/lynxdevices'), '/');

        Response::json([
            'device_id' => $deviceId,
            'serial' => $serial,
            'device_type' => $deviceType,
            'display_name' => $displayName,
            'status' => 'pre_provisioned',
            'connection_status' => 'not_connected',
            'connection_status_label' => Provisioning::connectionStatusLabel('not_connected'),
            'claim' => [
                'secret' => $claimSecret,
                'expires_at' => gmdate('c', (int) floor($claimExpires / 1000)),
                // Opaque app-scan payload (NOT a web URL). Encode this into the QR.
                'qr_payload' => $qrPayload,
                'qr' => $qrObject,
            ],
            'provisioning_blob' => [
                'device_id' => $deviceId,
                'device_type' => $deviceType,
                'serial' => $serial,
                'name' => $displayName,
                'display_name' => $displayName,
                'claim_secret' => $claimSecret,
                'qr_payload' => $qrPayload,
                'api_base' => $appBase,
            ],
        ], 201);
    }

    /**
     * DELETE /api/admin/devices/{device_id}
     * Also POST /api/admin/devices/{device_id}/unregister
     * Remove device registration from Ace Host (frees serial for re-register).
     */
    public static function unregister(): void
    {
        self::ensureDb();
        SchemaPatch::ensureDeviceDisplayName();
        SchemaPatch::ensureDeviceType();
        SchemaPatch::ensureConnectionStatus();
        $auth = AuthService::requireUser(['administrator', 'operator']);
        $deviceId = self::routeDeviceId();

        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT id, serial, device_type, display_name, status, owner_user_id
             FROM devices WHERE id = :id LIMIT 1'
        );
        $stmt->execute([':id' => $deviceId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            Response::error('not_found', 'Device not found', 404);
        }

        $now = self::nowMs();
        $pdo->beginTransaction();
        try {
            // ota_targets.device_id is ON DELETE RESTRICT — clear pins first.
            $pdo->prepare(
                'DELETE FROM ota_targets WHERE device_id = :device_id'
            )->execute([':device_id' => $deviceId]);

            $pdo->prepare(
                'UPDATE activity_log SET device_id = NULL WHERE device_id = :device_id'
            )->execute([':device_id' => $deviceId]);

            $del = $pdo->prepare('DELETE FROM devices WHERE id = :id');
            $del->execute([':id' => $deviceId]);
            if ($del->rowCount() < 1) {
                $pdo->rollBack();
                Response::error('not_found', 'Device not found', 404);
            }

            Activity::log('device.unregistered', $auth['user']['id'], null, [
                'device_id' => $deviceId,
                'serial' => $row['serial'],
                'device_type' => $row['device_type'] ?? 'lynx_led',
                'previous_status' => $row['status'],
                'previous_owner_user_id' => $row['owner_user_id'],
                'at' => $now,
            ]);

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        Response::json([
            'ok' => true,
            'unregistered' => true,
            'device_id' => $deviceId,
            'serial' => $row['serial'],
        ]);
    }

    /**
     * POST /api/admin/devices/{device_id}/reissue-claim
     * Rotate claim secret for a pre_provisioned device and return a fresh opaque claim QR once.
     * Plaintext secret is never stored; previous claim payloads become invalid immediately.
     */
    public static function reissueClaim(): void
    {
        self::ensureDb();
        SchemaPatch::ensureDeviceDisplayName();
        $auth = AuthService::requireUser(['administrator', 'operator']);
        $deviceId = self::routeDeviceId();

        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT id, serial, status FROM devices WHERE id = :id LIMIT 1'
        );
        $stmt->execute([':id' => $deviceId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            Response::error('not_found', 'Device not found', 404);
        }

        $status = (string) $row['status'];
        if ($status !== 'pre_provisioned') {
            Response::error(
                'conflict',
                'Claim QR re-issue is only allowed while status is pre_provisioned (current: '
                    . $status . ')',
                409
            );
        }

        $now = self::nowMs();
        // Match register: shorter secret → denser-friendly TFT QR (still 72h single-use).
        $claimSecret = DeviceAuth::mintSecret(16);
        $claimExpires = $now + self::CLAIM_TTL_MS;
        $qrPayload = Provisioning::claimQrPayload($deviceId, $claimSecret);
        $qrObject = Provisioning::claimQrObject($deviceId, $claimSecret);

        $upd = $pdo->prepare(
            'UPDATE devices
             SET claim_secret_hash = :claim_secret_hash,
                 claim_expires_at = :claim_expires_at,
                 claim_used_at = NULL,
                 updated_at = :updated_at
             WHERE id = :id AND status = :status'
        );
        $upd->execute([
            ':claim_secret_hash' => DeviceAuth::hashToken($claimSecret),
            ':claim_expires_at' => $claimExpires,
            ':updated_at' => $now,
            ':id' => $deviceId,
            ':status' => 'pre_provisioned',
        ]);
        if ($upd->rowCount() < 1) {
            Response::error('conflict', 'Device is no longer pre_provisioned', 409);
        }

        Activity::log('device.claim_reissued', $auth['user']['id'], $deviceId, [
            'serial' => $row['serial'],
        ]);

        Response::json([
            'device_id' => $deviceId,
            'serial' => $row['serial'],
            'status' => 'pre_provisioned',
            'claim' => [
                'secret' => $claimSecret,
                'expires_at' => gmdate('c', (int) floor($claimExpires / 1000)),
                'qr_payload' => $qrPayload,
                'qr' => $qrObject,
            ],
        ]);
    }

    /**
     * POST /api/admin/devices/{device_id}/issue-token
     * Admin/operator smoke helper: bind owner (caller) if needed and mint device_token once.
     */
    public static function issueToken(): void
    {
        self::ensureDb();
        $auth = AuthService::requireUser(['administrator', 'operator']);
        $deviceId = self::routeDeviceId();

        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT id, serial, status, owner_user_id FROM devices WHERE id = :id LIMIT 1'
        );
        $stmt->execute([':id' => $deviceId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            Response::error('not_found', 'Device not found', 404);
        }

        $status = (string) $row['status'];
        if (in_array($status, ['revoked', 'retired'], true)) {
            Response::error('conflict', 'Device is ' . $status, 409);
        }

        $now = self::nowMs();
        $token = DeviceAuth::mintToken();
        $ownerId = $row['owner_user_id'] ?: $auth['user']['id'];
        $newStatus = in_array($status, ['pre_provisioned', 'claimed'], true) ? 'claimed' : $status;

        $upd = $pdo->prepare(
            'UPDATE devices
             SET owner_user_id = :owner_user_id,
                 device_token_hash = :device_token_hash,
                 claim_secret_hash = NULL,
                 claim_expires_at = NULL,
                 claim_used_at = COALESCE(claim_used_at, :claim_used_at),
                 status = :status,
                 claimed_at = COALESCE(claimed_at, :claimed_at),
                 updated_at = :updated_at
             WHERE id = :id'
        );
        $upd->execute([
            ':owner_user_id' => $ownerId,
            ':device_token_hash' => DeviceAuth::hashToken($token),
            ':claim_used_at' => $now,
            ':status' => $newStatus,
            ':claimed_at' => $now,
            ':updated_at' => $now,
            ':id' => $deviceId,
        ]);

        Activity::log('device.token_rotated', $auth['user']['id'], $deviceId, [
            'via' => 'admin_issue_token',
            'previous_status' => $status,
        ]);

        $appBase = rtrim((string) Config::get('app_base', 'https://www.typhooneight.com/lynxdevices'), '/');
        Response::json([
            'device_id' => $deviceId,
            'serial' => $row['serial'],
            'status' => $newStatus,
            'owner_user_id' => $ownerId,
            'device_token' => $token,
            'http' => [
                'api_base' => $appBase,
                'auth' => 'Authorization: Bearer <device_token>',
                'headers' => ['X-Device-Id' => $deviceId],
                'paths' => [
                    'state' => '/api/device/state',
                    'cmd' => '/api/device/cmd',
                    'cmd_ack' => '/api/device/cmd/ack',
                    'lwt' => '/api/device/lwt',
                ],
            ],
        ]);
    }

    /**
     * POST /api/admin/devices/{device_id}/commands
     * Also used by owner route POST /api/devices/{device_id}/commands
     */
    public static function enqueueCommand(): void
    {
        self::ensureDb();
        $deviceId = self::routeDeviceId();
        $ctx = DeviceAccess::requireControl($deviceId);
        $device = $ctx['device'];
        $auth = $ctx['auth'];

        if (in_array((string) $device['status'], ['revoked', 'retired', 'pre_provisioned'], true)) {
            Response::error('conflict', 'Device cannot accept commands in status ' . $device['status'], 409);
        }

        $body = Request::jsonBody();
        $op = isset($body['op']) ? (string) $body['op'] : '';
        $deviceType = DeviceTypes::normalizeOrDefault(
            isset($device['device_type']) ? (string) $device['device_type'] : null
        );
        $allowed = DeviceTypes::allowedOps($deviceType);
        if (!in_array($op, $allowed, true)) {
            Response::error('invalid_op', 'Unknown or missing op for device_type ' . $deviceType, 400);
        }

        $payload = $body['payload'] ?? [];
        if (!is_array($payload)) {
            Response::error('invalid_body', 'payload must be an object', 400);
        }

        // Default 5 min so brief SoftAP/Wi‑Fi flaps don't drop set_pump before poll.
        $ttlMs = isset($body['ttl_ms']) ? (int) $body['ttl_ms'] : 300_000;
        if ($ttlMs < 0) {
            $ttlMs = 0;
        }
        if ($ttlMs > 3_600_000) {
            $ttlMs = 3_600_000;
        }

        $now = self::nowMs();
        $pdo = Database::pdo();
        $extraCommands = [];

        // Colour-cycle: validate + persist group mode before enqueue.
        if ($op === 'set_colour_cycle') {
            $existing = ColourGroups::loadForDevice($pdo, $deviceId);
            $groups = ColourGroups::applyCyclePayload($existing, $payload);
            ColourGroups::saveForDevice($pdo, $deviceId, $groups, $now);
            // Normalize payload to the stored group snapshot.
            foreach ($groups as $g) {
                if ((string) $g['id'] === trim((string) ($payload['group_id'] ?? ''))) {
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
                    break;
                }
            }
        }

        // Preset recall stops any running cycle (architecture §7a).
        if ($op === 'recall_preset') {
            $existing = ColourGroups::loadForDevice($pdo, $deviceId);
            $stopped = ColourGroups::stopAllCycles($existing);
            if ($stopped['stopped'] !== []) {
                ColourGroups::saveForDevice($pdo, $deviceId, $stopped['groups'], $now);
                foreach ($stopped['stopped'] as $groupId) {
                    $stopId = Uuid::v4();
                    $stopJson = json_encode([
                        'op' => 'set_colour_cycle',
                        'payload' => [
                            'group_id' => $groupId,
                            'mode' => 'static',
                        ],
                    ], JSON_UNESCAPED_SLASHES);
                    $stopIns = $pdo->prepare(
                        'INSERT INTO device_command_queue
                            (id, device_id, payload_json, created_at, expires_at, delivered_at, acked_at)
                         VALUES
                            (:id, :device_id, :payload_json, :created_at, :expires_at, NULL, NULL)'
                    );
                    $expiresStop = $ttlMs > 0 ? $now + $ttlMs : null;
                    $stopIns->execute([
                        ':id' => $stopId,
                        ':device_id' => $deviceId,
                        ':payload_json' => $stopJson,
                        ':created_at' => $now,
                        ':expires_at' => $expiresStop,
                    ]);
                    $extraCommands[] = [
                        'id' => $stopId,
                        'op' => 'set_colour_cycle',
                        'group_id' => $groupId,
                        'mode' => 'static',
                    ];
                    Activity::log('device.cmd_enqueued', $auth['user']['id'], $deviceId, [
                        'cmd_id' => $stopId,
                        'op' => 'set_colour_cycle',
                        'reason' => 'preset_recall_stop_cycle',
                        'group_id' => $groupId,
                    ]);
                }
            }
        }

        $cmdId = Uuid::v4();
        $expiresAt = $ttlMs > 0 ? $now + $ttlMs : null;
        $payloadJson = json_encode([
            'op' => $op,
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
            ':expires_at' => $expiresAt,
        ]);

        Activity::log('device.cmd_enqueued', $auth['user']['id'], $deviceId, [
            'cmd_id' => $cmdId,
            'op' => $op,
        ]);

        $response = [
            'ok' => true,
            'command' => [
                'id' => $cmdId,
                'device_id' => $deviceId,
                'op' => $op,
                'created_at' => $now,
                'expires_at' => $expiresAt,
            ],
        ];
        if ($extraCommands !== []) {
            $response['stopped_cycles'] = $extraCommands;
        }

        Response::json($response, 201);
    }

    private static function routeDeviceId(): string
    {
        $id = Request::routeParam('device_id');
        if ($id === null || !DeviceAuth::isUuid($id)) {
            Response::error('invalid_device_id', 'device_id path must be a UUID', 400);
        }
        return strtolower($id);
    }

    private static function generateSerial(string $deviceType = DeviceTypes::DEFAULT): string
    {
        // Crockford base32 alphabet (no I,L,O,U).
        $alphabet = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
        $bytes = random_bytes(8);
        $out = '';
        for ($i = 0; $i < 8; $i++) {
            $out .= $alphabet[ord($bytes[$i]) % 32];
        }
        return DeviceTypes::serialPrefix($deviceType) . $out;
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
