<?php
declare(strict_types=1);

namespace Lynx\Controllers;

use Lynx\Activity;
use Lynx\Auth\AuthService;
use Lynx\Auth\DeviceAuth;
use Lynx\Config;
use Lynx\Database;
use Lynx\DeviceAccess;
use Lynx\Provisioning;
use Lynx\Request;
use Lynx\Response;
use Lynx\SchemaPatch;
use Lynx\Uuid;
use PDO;

/**
 * Claim QR bind + share invite create/accept (session auth).
 * Opaque Lynx Devices QR + legacy URL/JSON — see docs/provisioning-qr-spec.md.
 */
final class ClaimShareController
{
    private const CLAIM_TTL_MS = 72 * 60 * 60 * 1000;
    private const SHARE_TTL_MS = 24 * 60 * 60 * 1000;

    /** POST /api/devices/claim */
    public static function claim(): void
    {
        self::ensureDb();
        SchemaPatch::ensureDeviceDisplayName();
        SchemaPatch::ensureDeviceType();
        SchemaPatch::ensureConnectionStatus();
        $auth = AuthService::requireUser(null, false);
        $body = Request::jsonBody();

        $rawPayload = self::pickString($body, ['qr_payload', 'payload', 'raw']);
        $parsed = Provisioning::parseClaimInput($rawPayload, $body);
        if ($parsed === null) {
            Response::error(
                'invalid_body',
                'Provide qr_payload (opaque lynxdevices:claim:…) or device_id + claim_secret',
                400
            );
        }

        $deviceId = $parsed['device_id'];
        $secret = $parsed['claim_secret'];
        $version = $parsed['v'];
        if (isset($body['kind']) && (string) $body['kind'] !== 'claim' && $body['kind'] !== '') {
            Response::error('invalid_body', 'kind must be claim when present', 400);
        }
        if ($version !== 1) {
            Response::error('invalid_body', 'v must be 1', 400);
        }
        if ($secret === '') {
            Response::error('invalid_body', 'device_id and claim_secret are required', 400);
        }
        if (!DeviceAuth::isUuid($deviceId)) {
            Response::error('invalid_device_id', 'device_id must be a UUID', 400);
        }

        $rotate = !empty($body['rotate']) || Request::queryInt('rotate', 0) === 1;
        $pdo = Database::pdo();
            $stmt = $pdo->prepare(
            'SELECT id, serial, device_type, display_name, status, connection_status,
                    owner_user_id, device_token_hash,
                    claim_secret_hash, claim_expires_at, claim_used_at
             FROM devices WHERE id = :id LIMIT 1 FOR UPDATE'
        );

        $now = self::nowMs();
        $pdo->beginTransaction();
        try {
            $stmt->execute([':id' => $deviceId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row === false) {
                $pdo->rollBack();
                Response::error('not_found', 'Device not found', 404);
            }

            $status = (string) $row['status'];
            $ownerId = $row['owner_user_id'] !== null ? (string) $row['owner_user_id'] : null;
            $callerId = (string) $auth['user']['id'];

            // Idempotent same-owner claim: do not re-mint token unless rotate=1.
            if ($ownerId !== null && hash_equals($ownerId, $callerId)
                && in_array($status, ['claimed', 'online', 'offline'], true)
            ) {
                if (!$rotate) {
                    $pdo->commit();
                    Response::json(self::claimSuccessPayload(
                        $deviceId,
                        (string) $row['serial'],
                        (string) ($row['device_type'] ?? 'lynx_led'),
                        $row['display_name'] !== null ? (string) $row['display_name'] : null,
                        (string) ($row['connection_status'] ?? 'not_connected'),
                        $status,
                        $callerId,
                        null
                    ));
                }
                // rotate below after secret check skipped for owner re-mint
                $token = DeviceAuth::mintToken();
                $upd = $pdo->prepare(
                    'UPDATE devices
                     SET device_token_hash = :hash, updated_at = :updated_at
                     WHERE id = :id'
                );
                $upd->execute([
                    ':hash' => DeviceAuth::hashToken($token),
                    ':updated_at' => $now,
                    ':id' => $deviceId,
                ]);
                Activity::log('device.token_rotated', $callerId, $deviceId, [
                    'via' => 'claim_rotate',
                ]);
                $pdo->commit();
                Response::json(self::claimSuccessPayload(
                    $deviceId,
                    (string) $row['serial'],
                    (string) ($row['device_type'] ?? 'lynx_led'),
                    $row['display_name'] !== null ? (string) $row['display_name'] : null,
                    (string) ($row['connection_status'] ?? 'not_connected'),
                    $status,
                    $callerId,
                    $token
                ));
            }

            if ($ownerId !== null && !hash_equals($ownerId, $callerId)) {
                $pdo->rollBack();
                Response::error('forbidden', 'Device already owned by another user', 403);
            }

            if ($status !== 'pre_provisioned') {
                $pdo->rollBack();
                Response::error('conflict', 'Device is not claimable (status ' . $status . ')', 409);
            }

            $hash = $row['claim_secret_hash'] !== null ? (string) $row['claim_secret_hash'] : '';
            $expires = $row['claim_expires_at'] !== null ? (int) $row['claim_expires_at'] : 0;
            $used = $row['claim_used_at'] !== null;

            if ($hash === '' || $used || $expires <= 0 || $expires < $now
                || !hash_equals($hash, DeviceAuth::hashToken($secret))
            ) {
                $pdo->rollBack();
                Response::error('gone', 'Claim secret is invalid, expired, or already used', 410);
            }

            $token = DeviceAuth::mintToken();
            $upd = $pdo->prepare(
                'UPDATE devices
                 SET owner_user_id = :owner_user_id,
                     device_token_hash = :device_token_hash,
                     claim_secret_hash = NULL,
                     claim_expires_at = NULL,
                     claim_used_at = :claim_used_at,
                     status = :status,
                     claimed_at = :claimed_at,
                     updated_at = :updated_at
                 WHERE id = :id'
            );
            $upd->execute([
                ':owner_user_id' => $callerId,
                ':device_token_hash' => DeviceAuth::hashToken($token),
                ':claim_used_at' => $now,
                ':status' => 'claimed',
                ':claimed_at' => $now,
                ':updated_at' => $now,
                ':id' => $deviceId,
            ]);

            Activity::log('device.claimed', $callerId, $deviceId, [
                'serial' => $row['serial'],
            ]);

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        Response::json(self::claimSuccessPayload(
            $deviceId,
            (string) $row['serial'],
            (string) ($row['device_type'] ?? 'lynx_led'),
            $row['display_name'] !== null ? (string) $row['display_name'] : null,
            (string) ($row['connection_status'] ?? 'not_connected'),
            'claimed',
            $callerId,
            $token
        ));
    }

    /**
     * POST /api/devices/{device_id}/release
     * Owner (or admin) clears ownership → pre_provisioned with a fresh claim QR.
     * Used by iOS "Remove Device" and admin reset-without-delete.
     */
    public static function release(): void
    {
        self::ensureDb();
        SchemaPatch::ensureDeviceDisplayName();
        SchemaPatch::ensureDeviceType();
        SchemaPatch::ensureHomeLocations();
        SchemaPatch::ensureConnectionStatus();
        $deviceId = self::routeDeviceId();
        $ctx = DeviceAccess::requireOwnerOrAdmin($deviceId);
        $device = $ctx['device'];

        $status = (string) $device['status'];
        if (in_array($status, ['pre_provisioned', 'retired'], true)) {
            Response::error('conflict', 'Device is already ' . $status, 409);
        }

        $now = self::nowMs();
        $claimSecret = DeviceAuth::mintToken();
        $claimExpires = $now + self::CLAIM_TTL_MS;
        $qrPayload = Provisioning::claimQrPayload($deviceId, $claimSecret);
        $qrObject = Provisioning::claimQrObject($deviceId, $claimSecret);
        $pdo = Database::pdo();

        $pdo->beginTransaction();
        try {
            $pdo->prepare(
                'UPDATE device_shares SET revoked_at = :now
                 WHERE device_id = :device_id AND revoked_at IS NULL'
            )->execute([':now' => $now, ':device_id' => $deviceId]);

            $pdo->prepare(
                'UPDATE share_invites SET revoked_at = :now
                 WHERE device_id = :device_id AND revoked_at IS NULL'
            )->execute([':now' => $now, ':device_id' => $deviceId]);

            $upd = $pdo->prepare(
                'UPDATE devices
                 SET owner_user_id = NULL,
                     device_token_hash = NULL,
                     claim_secret_hash = :claim_secret_hash,
                     claim_expires_at = :claim_expires_at,
                     claim_used_at = NULL,
                     claimed_at = NULL,
                     location_id = NULL,
                     status = :status,
                     connection_status = :connection_status,
                     connection_status_updated_at = :connection_status_updated_at,
                     updated_at = :updated_at
                 WHERE id = :id'
            );
            $upd->execute([
                ':claim_secret_hash' => DeviceAuth::hashToken($claimSecret),
                ':claim_expires_at' => $claimExpires,
                ':status' => 'pre_provisioned',
                ':connection_status' => 'not_connected',
                ':connection_status_updated_at' => $now,
                ':updated_at' => $now,
                ':id' => $deviceId,
            ]);

            Activity::log('device.released', $ctx['auth']['user']['id'], $deviceId, [
                'serial' => $device['serial'],
                'previous_status' => $status,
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
            'device_id' => $deviceId,
            'serial' => $device['serial'],
            'device_type' => $device['device_type'] ?? 'lynx_led',
            'display_name' => $device['display_name'] ?? null,
            'status' => 'pre_provisioned',
            'connection_status' => 'not_connected',
            'connection_status_label' => Provisioning::connectionStatusLabel('not_connected'),
            'claim' => [
                'secret' => $claimSecret,
                'expires_at' => gmdate('c', (int) floor($claimExpires / 1000)),
                'qr_payload' => $qrPayload,
                'qr' => $qrObject,
            ],
        ]);
    }

    /** POST /api/devices/{device_id}/shares — owner creates invite */
    public static function createShare(): void
    {
        self::ensureDb();
        $deviceId = self::routeDeviceId();
        $ctx = DeviceAccess::requireOwnerOrAdmin($deviceId);
        $device = $ctx['device'];

        if (in_array((string) $device['status'], ['pre_provisioned', 'revoked', 'retired'], true)) {
            Response::error('conflict', 'Device cannot be shared in status ' . $device['status'], 409);
        }

        $body = Request::jsonBody();
        $maxUses = isset($body['max_uses']) ? (int) $body['max_uses'] : 1;
        if ($maxUses < 1 || $maxUses > 10) {
            Response::error('invalid_body', 'max_uses must be 1..10', 400);
        }

        $ttlMs = isset($body['ttl_ms']) ? (int) $body['ttl_ms'] : self::SHARE_TTL_MS;
        if ($ttlMs < 60_000) {
            $ttlMs = 60_000;
        }
        if ($ttlMs > 7 * 24 * 60 * 60 * 1000) {
            $ttlMs = 7 * 24 * 60 * 60 * 1000;
        }

        $now = self::nowMs();
        $secret = DeviceAuth::mintSecret(24);
        $inviteId = Uuid::v4();
        $expires = $now + $ttlMs;

        $pdo = Database::pdo();
        $ins = $pdo->prepare(
            'INSERT INTO share_invites
                (id, device_id, created_by, secret_hash, max_uses, use_count, expires_at, revoked_at, created_at)
             VALUES
                (:id, :device_id, :created_by, :secret_hash, :max_uses, 0, :expires_at, NULL, :created_at)'
        );
        $ins->execute([
            ':id' => $inviteId,
            ':device_id' => $deviceId,
            ':created_by' => $ctx['auth']['user']['id'],
            ':secret_hash' => DeviceAuth::hashToken($secret),
            ':max_uses' => $maxUses,
            ':expires_at' => $expires,
            ':created_at' => $now,
        ]);

        Activity::log('device.share_created', $ctx['auth']['user']['id'], $deviceId, [
            'invite_id' => $inviteId,
            'max_uses' => $maxUses,
        ]);

        $appBase = rtrim((string) Config::get('app_base', 'https://www.typhooneight.com/lynxdevices'), '/');
        $qrUrl = $appBase . '/share?d=' . rawurlencode($deviceId)
            . '&i=' . rawurlencode($secret) . '&v=1';

        Response::json([
            'ok' => true,
            'invite' => [
                'id' => $inviteId,
                'device_id' => $deviceId,
                'serial' => $device['serial'],
                'secret' => $secret,
                'max_uses' => $maxUses,
                'use_count' => 0,
                'expires_at' => gmdate('c', (int) floor($expires / 1000)),
                'qr_url' => $qrUrl,
            ],
        ], 201);
    }

    /** POST /api/devices/{device_id}/shares/accept */
    public static function acceptShare(): void
    {
        self::ensureDb();
        $deviceId = self::routeDeviceId();
        $auth = AuthService::requireUser(null, false);
        $body = Request::jsonBody();

        $secret = self::pickString($body, ['invite_secret', 'i', 'secret']);
        $version = isset($body['v']) ? (int) $body['v'] : 1;
        if (isset($body['kind']) && (string) $body['kind'] !== 'share' && $body['kind'] !== '') {
            Response::error('invalid_body', 'kind must be share when present', 400);
        }
        if ($version !== 1) {
            Response::error('invalid_body', 'v must be 1', 400);
        }
        if ($secret === null || $secret === '') {
            Response::error('invalid_body', 'invite_secret is required', 400);
        }

        $pdo = Database::pdo();
        $now = self::nowMs();
        $callerId = (string) $auth['user']['id'];

        $dev = $pdo->prepare(
            'SELECT id, serial, status, owner_user_id FROM devices WHERE id = :id LIMIT 1'
        );
        $dev->execute([':id' => $deviceId]);
        $device = $dev->fetch(PDO::FETCH_ASSOC);
        if ($device === false) {
            Response::error('not_found', 'Device not found', 404);
        }
        if (in_array((string) $device['status'], ['pre_provisioned', 'revoked', 'retired'], true)) {
            Response::error('conflict', 'Device cannot accept shares in status ' . $device['status'], 409);
        }

        if ($device['owner_user_id'] !== null
            && hash_equals((string) $device['owner_user_id'], $callerId)
        ) {
            Response::json([
                'ok' => true,
                'device_id' => $deviceId,
                'serial' => $device['serial'],
                'access' => 'owner',
                'message' => 'You already own this device',
            ]);
        }

        // Idempotent: already shared
        $existing = $pdo->prepare(
            'SELECT id FROM device_shares
             WHERE device_id = :device_id AND user_id = :user_id AND revoked_at IS NULL
             LIMIT 1'
        );
        $existing->execute([':device_id' => $deviceId, ':user_id' => $callerId]);
        $existingId = $existing->fetchColumn();
        if ($existingId) {
            Response::json([
                'ok' => true,
                'device_id' => $deviceId,
                'serial' => $device['serial'],
                'access' => 'shared',
                'share_id' => (string) $existingId,
                'idempotent' => true,
            ]);
        }

        $pdo->beginTransaction();
        try {
            $inv = $pdo->prepare(
                'SELECT id, secret_hash, max_uses, use_count, expires_at, revoked_at, created_by
                 FROM share_invites
                 WHERE device_id = :device_id AND revoked_at IS NULL
                 ORDER BY created_at DESC
                 FOR UPDATE'
            );
            $inv->execute([':device_id' => $deviceId]);
            $invite = null;
            while ($row = $inv->fetch(PDO::FETCH_ASSOC)) {
                if (hash_equals((string) $row['secret_hash'], DeviceAuth::hashToken($secret))) {
                    $invite = $row;
                    break;
                }
            }

            if ($invite === null) {
                $pdo->rollBack();
                Response::error('gone', 'Share invite is invalid or revoked', 410);
            }
            if ((int) $invite['expires_at'] < $now) {
                $pdo->rollBack();
                Response::error('gone', 'Share invite expired', 410);
            }
            if ((int) $invite['use_count'] >= (int) $invite['max_uses']) {
                $pdo->rollBack();
                Response::error('gone', 'Share invite has no remaining uses', 410);
            }

            $shareId = Uuid::v4();
            $ins = $pdo->prepare(
                'INSERT INTO device_shares
                    (id, device_id, user_id, invited_by, created_at, revoked_at)
                 VALUES
                    (:id, :device_id, :user_id, :invited_by, :created_at, NULL)'
            );
            $ins->execute([
                ':id' => $shareId,
                ':device_id' => $deviceId,
                ':user_id' => $callerId,
                ':invited_by' => $invite['created_by'],
                ':created_at' => $now,
            ]);

            $bump = $pdo->prepare(
                'UPDATE share_invites SET use_count = use_count + 1 WHERE id = :id'
            );
            $bump->execute([':id' => $invite['id']]);

            Activity::log('device.share_accepted', $callerId, $deviceId, [
                'invite_id' => $invite['id'],
                'share_id' => $shareId,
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
            'device_id' => $deviceId,
            'serial' => $device['serial'],
            'access' => 'shared',
            'share_id' => $shareId,
        ]);
    }

    /** GET /api/devices/{device_id}/shares — list invites + active shares */
    public static function listShares(): void
    {
        self::ensureDb();
        $deviceId = self::routeDeviceId();
        $ctx = DeviceAccess::requireOwnerOrAdmin($deviceId);
        $pdo = Database::pdo();
        $now = self::nowMs();

        $inv = $pdo->prepare(
            'SELECT id, max_uses, use_count, expires_at, revoked_at, created_at, created_by
             FROM share_invites WHERE device_id = :device_id
             ORDER BY created_at DESC LIMIT 50'
        );
        $inv->execute([':device_id' => $deviceId]);
        $invites = [];
        while ($row = $inv->fetch(PDO::FETCH_ASSOC)) {
            $active = $row['revoked_at'] === null
                && (int) $row['expires_at'] >= $now
                && (int) $row['use_count'] < (int) $row['max_uses'];
            $invites[] = [
                'id' => $row['id'],
                'max_uses' => (int) $row['max_uses'],
                'use_count' => (int) $row['use_count'],
                'expires_at' => (int) $row['expires_at'],
                'revoked_at' => $row['revoked_at'] !== null ? (int) $row['revoked_at'] : null,
                'created_at' => (int) $row['created_at'],
                'active' => $active,
            ];
        }

        $sh = $pdo->prepare(
            'SELECT s.id, s.user_id, s.created_at, s.revoked_at, u.email, u.display_name
             FROM device_shares s
             LEFT JOIN users u ON u.id = s.user_id
             WHERE s.device_id = :device_id
             ORDER BY s.created_at DESC LIMIT 100'
        );
        $sh->execute([':device_id' => $deviceId]);
        $shares = [];
        while ($row = $sh->fetch(PDO::FETCH_ASSOC)) {
            $shares[] = [
                'id' => $row['id'],
                'user_id' => $row['user_id'],
                'email' => $row['email'],
                'display_name' => $row['display_name'],
                'created_at' => (int) $row['created_at'],
                'revoked_at' => $row['revoked_at'] !== null ? (int) $row['revoked_at'] : null,
                'active' => $row['revoked_at'] === null,
            ];
        }

        Response::json([
            'device_id' => $deviceId,
            'serial' => $ctx['device']['serial'],
            'invites' => $invites,
            'shares' => $shares,
        ]);
    }

    /** POST /api/devices/{device_id}/shares/revoke — revoke invite and/or share */
    public static function revokeShare(): void
    {
        self::ensureDb();
        $deviceId = self::routeDeviceId();
        $ctx = DeviceAccess::requireOwnerOrAdmin($deviceId);
        $body = Request::jsonBody();
        $now = self::nowMs();
        $pdo = Database::pdo();
        $revoked = ['invites' => 0, 'shares' => 0];

        if (!empty($body['invite_id']) && is_string($body['invite_id'])) {
            $upd = $pdo->prepare(
                'UPDATE share_invites SET revoked_at = :now
                 WHERE id = :id AND device_id = :device_id AND revoked_at IS NULL'
            );
            $upd->execute([
                ':now' => $now,
                ':id' => $body['invite_id'],
                ':device_id' => $deviceId,
            ]);
            $revoked['invites'] = $upd->rowCount();
        }

        if (!empty($body['share_id']) && is_string($body['share_id'])) {
            $upd = $pdo->prepare(
                'UPDATE device_shares SET revoked_at = :now
                 WHERE id = :id AND device_id = :device_id AND revoked_at IS NULL'
            );
            $upd->execute([
                ':now' => $now,
                ':id' => $body['share_id'],
                ':device_id' => $deviceId,
            ]);
            $revoked['shares'] = $upd->rowCount();
        }

        if (!empty($body['user_id']) && is_string($body['user_id'])) {
            $upd = $pdo->prepare(
                'UPDATE device_shares SET revoked_at = :now
                 WHERE user_id = :user_id AND device_id = :device_id AND revoked_at IS NULL'
            );
            $upd->execute([
                ':now' => $now,
                ':user_id' => $body['user_id'],
                ':device_id' => $deviceId,
            ]);
            $revoked['shares'] += $upd->rowCount();
        }

        if ($revoked['invites'] === 0 && $revoked['shares'] === 0) {
            Response::error('not_found', 'Nothing to revoke (provide invite_id, share_id, or user_id)', 404);
        }

        Activity::log('device.share_revoked', $ctx['auth']['user']['id'], $deviceId, $revoked);
        Response::json(['ok' => true, 'revoked' => $revoked]);
    }

    /**
     * @param array<string, mixed> $body
     * @param list<string> $keys
     */
    private static function pickString(array $body, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (isset($body[$key]) && is_string($body[$key]) && trim($body[$key]) !== '') {
                return trim($body[$key]);
            }
        }
        return null;
    }

    /** @return array<string, mixed> */
    private static function claimSuccessPayload(
        string $deviceId,
        string $serial,
        string $deviceType,
        ?string $displayName,
        string $connectionStatus,
        string $status,
        string $ownerUserId,
        ?string $deviceToken
    ): array {
        $appBase = rtrim((string) Config::get('app_base', 'https://www.typhooneight.com/lynxdevices'), '/');
        $out = [
            'device_id' => $deviceId,
            'serial' => $serial,
            'device_type' => $deviceType,
            'display_name' => $displayName,
            'status' => $status,
            'connection_status' => $connectionStatus,
            'connection_status_label' => Provisioning::connectionStatusLabel($connectionStatus),
            'owner_user_id' => $ownerUserId,
            'provisioning' => [
                // Bluetooth LE handoff (ESP32+). SoftAP is legacy; ESP8266 BLE shortfall ignored — fleet → ESP32.
                'mode' => 'bluetooth',
                'ble_name_prefix' => 'Lynx-',
                'http' => [
                    'api_base' => $appBase,
                    'device_id' => $deviceId,
                    'auth' => 'Authorization: Bearer <device_token>',
                    'paths' => [
                        'state' => '/api/device/state',
                        'cmd' => '/api/device/cmd',
                        'cmd_ack' => '/api/device/cmd/ack',
                        'lwt' => '/api/device/lwt',
                    ],
                    'logical_topics' => [
                        'state' => 'lynx/' . $deviceId . '/state',
                        'cmd' => 'lynx/' . $deviceId . '/cmd',
                        'lwt' => 'lynx/' . $deviceId . '/lwt',
                    ],
                ],
            ],
        ];
        if ($deviceToken !== null) {
            $out['provisioning']['device_token'] = $deviceToken;
            $out['provisioning']['http']['auth'] = 'Authorization: Bearer ' . $deviceToken;
        }
        return $out;
    }

    private static function routeDeviceId(): string
    {
        $id = Request::routeParam('device_id');
        if ($id === null || !DeviceAuth::isUuid($id)) {
            Response::error('invalid_device_id', 'device_id path must be a UUID', 400);
        }
        return strtolower($id);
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
