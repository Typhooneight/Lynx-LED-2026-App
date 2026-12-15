<?php
declare(strict_types=1);

namespace Lynx;

use PDO;

/**
 * Derive live online/offline from last_seen_at + heartbeat TTL.
 *
 * devices.status sticks at "online" after a successful state POST until an
 * explicit LWT/offline. When Wi‑Fi drops the device cannot POST offline, so
 * app/portal kept showing online and pump cmds expired undelivered.
 */
final class DevicePresence
{
    public static function heartbeatTtlMs(): int
    {
        $ttl = (int) Config::get('device_heartbeat_ttl_ms', 90_000);
        if ($ttl < 15_000) {
            $ttl = 15_000;
        }
        if ($ttl > 3_600_000) {
            $ttl = 3_600_000;
        }
        return $ttl;
    }

    public static function nowMs(): int
    {
        return (int) round(microtime(true) * 1000);
    }

    /**
     * Effective status for API responses. Only remaps sticky "online" → "offline"
     * when last_seen is missing or older than the heartbeat TTL.
     */
    public static function effectiveStatus(string $status, mixed $lastSeenAt, ?int $nowMs = null): string
    {
        if ($status !== 'online') {
            return $status;
        }
        $now = $nowMs ?? self::nowMs();
        $seen = $lastSeenAt !== null && $lastSeenAt !== '' ? (int) $lastSeenAt : null;
        if ($seen === null || ($now - $seen) > self::heartbeatTtlMs()) {
            return 'offline';
        }
        return 'online';
    }

    /**
     * Persist sticky online → offline when TTL elapsed (best-effort; safe to call often).
     *
     * @return string effective status after reconcile
     */
    public static function reconcile(PDO $pdo, string $deviceId, string $status, mixed $lastSeenAt): string
    {
        $effective = self::effectiveStatus($status, $lastSeenAt);
        if ($status === 'online' && $effective === 'offline') {
            $now = self::nowMs();
            try {
                $stmt = $pdo->prepare(
                    "UPDATE devices
                     SET status = 'offline', updated_at = :updated_at
                     WHERE id = :id AND status = 'online'"
                );
                $stmt->execute([
                    ':updated_at' => $now,
                    ':id' => $deviceId,
                ]);
                if ($stmt->rowCount() > 0) {
                    Activity::log('device.offline', null, $deviceId, [
                        'from' => 'online',
                        'via' => 'heartbeat_ttl',
                        'ttl_ms' => self::heartbeatTtlMs(),
                    ]);
                }
            } catch (\Throwable $e) {
                // Still return effective status for the response even if persist fails.
            }
        }
        return $effective;
    }
}
