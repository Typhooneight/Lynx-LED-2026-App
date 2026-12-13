<?php
declare(strict_types=1);

namespace Lynx\Auth;

use Lynx\Database;
use Lynx\Request;
use Lynx\Response;
use Lynx\SchemaPatch;
use PDO;

/**
 * Device Bearer (or X-Device-Token) + X-Device-Id ACL.
 * Token → SHA-256 → devices.device_token_hash; scoped to one device_id.
 */
final class DeviceAuth
{
    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /** URL-safe base64 (~43 chars) from 32 random bytes. */
    public static function mintToken(): string
    {
        return self::mintSecret(32);
    }

    /** URL-safe base64 from N random bytes (claim=32, share invite=24). */
    public static function mintSecret(int $bytes = 32): string
    {
        if ($bytes < 16) {
            $bytes = 16;
        }
        if ($bytes > 64) {
            $bytes = 64;
        }
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }

    /**
     * @return array<string, mixed> devices row (no secrets)
     */
    public static function requireDevice(): array
    {
        $token = Request::deviceToken();
        if ($token === null || $token === '') {
            Response::error('unauthenticated', 'Device token required', 401);
        }

        $headerDeviceId = Request::header('X-Device-Id');
        if ($headerDeviceId === null || $headerDeviceId === '') {
            Response::error('unauthenticated', 'X-Device-Id header required', 401);
        }
        $headerDeviceId = strtolower(trim($headerDeviceId));
        if (!self::isUuid($headerDeviceId)) {
            Response::error('invalid_device_id', 'X-Device-Id must be a UUID', 400);
        }

        $pdo = Database::pdo();
        // Best-effort patches so SELECT columns exist on Ace Host without shell migrate.
        try {
            SchemaPatch::ensureDeviceType();
            SchemaPatch::ensureConnectionStatus();
        } catch (\Throwable) {
            // Continue; SELECT may still work on fully migrated DBs.
        }
        $stmt = $pdo->prepare(
            'SELECT id, serial, device_type, status, connection_status, owner_user_id,
                    device_token_hash, firmware_version, hw_revision,
                    last_seen_at, claimed_at, created_at, updated_at
             FROM devices
             WHERE device_token_hash = :hash
             LIMIT 1'
        );
        $stmt->execute([':hash' => self::hashToken($token)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row === false) {
            Response::error('unauthenticated', 'Invalid device token', 401);
        }

        $deviceId = strtolower((string) $row['id']);
        if (!hash_equals($deviceId, $headerDeviceId)) {
            Response::error('forbidden', 'Token does not match X-Device-Id', 403);
        }

        $status = (string) $row['status'];
        if ($status === 'revoked' || $status === 'retired') {
            Response::error('forbidden', 'Device is ' . $status, 403);
        }
        if ($status === 'pre_provisioned') {
            Response::error('forbidden', 'Device is not claimed', 403);
        }
        if (empty($row['device_token_hash'])) {
            Response::error('unauthenticated', 'Invalid device token', 401);
        }

        $row['id'] = $deviceId;
        return $row;
    }

    public static function isUuid(string $value): bool
    {
        return (bool) preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            strtolower($value)
        );
    }
}
