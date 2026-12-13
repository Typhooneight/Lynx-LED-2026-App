<?php
declare(strict_types=1);

namespace Lynx;

use Lynx\Auth\AuthService;
use Lynx\Auth\DeviceAuth;
use PDO;

/**
 * Session-auth ACL for devices the caller owns, is shared into, or staff can operate.
 */
final class DeviceAccess
{
    /**
     * @return array{auth: array{user: array<string, mixed>, session_id: string, token: string}, device: array<string, mixed>, access: string}
     */
    public static function requireControl(string $deviceId, bool $allowMustChange = false): array
    {
        $auth = AuthService::requireUser(null, $allowMustChange);
        $deviceId = strtolower($deviceId);
        if (!DeviceAuth::isUuid($deviceId)) {
            Response::error('invalid_device_id', 'device_id path must be a UUID', 400);
        }

        SchemaPatch::ensureDeviceDisplayName();
        SchemaPatch::ensureDeviceType();
        SchemaPatch::ensureHomeLocations();
        SchemaPatch::ensureConnectionStatus();
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT id, serial, device_type, display_name, location_id, status, connection_status,
                    connection_status_updated_at, owner_user_id, firmware_version, last_seen_at,
                    claimed_at, created_at, updated_at, notes, hw_revision
             FROM devices WHERE id = :id LIMIT 1'
        );
        $stmt->execute([':id' => $deviceId]);
        $device = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($device === false) {
            Response::error('not_found', 'Device not found', 404);
        }

        $role = (string) $auth['user']['role'];
        $isStaff = in_array($role, ['administrator', 'operator'], true);
        $isOwner = $device['owner_user_id'] !== null
            && hash_equals((string) $device['owner_user_id'], (string) $auth['user']['id']);

        $access = 'staff';
        if (!$isStaff && !$isOwner) {
            $share = $pdo->prepare(
                'SELECT id FROM device_shares
                 WHERE device_id = :device_id AND user_id = :user_id AND revoked_at IS NULL
                 LIMIT 1'
            );
            $share->execute([
                ':device_id' => $deviceId,
                ':user_id' => $auth['user']['id'],
            ]);
            if (!$share->fetchColumn()) {
                Response::error('forbidden', 'Not allowed to control this device', 403);
            }
            $access = 'shared';
        } elseif ($isOwner) {
            $access = 'owner';
        }

        $device['id'] = strtolower((string) $device['id']);
        return [
            'auth' => $auth,
            'device' => $device,
            'access' => $access,
        ];
    }

    /**
     * Owner or administrator only (rename, create share invites).
     *
     * @return array{auth: array{user: array<string, mixed>, session_id: string, token: string}, device: array<string, mixed>, access: string}
     */
    public static function requireOwnerOrAdmin(string $deviceId, bool $allowMustChange = false): array
    {
        $ctx = self::requireControl($deviceId, $allowMustChange);
        $role = (string) $ctx['auth']['user']['role'];
        $isAdmin = $role === 'administrator';
        if ($ctx['access'] !== 'owner' && !$isAdmin) {
            Response::error('forbidden', 'Owner or administrator required', 403);
        }
        return $ctx;
    }
}
