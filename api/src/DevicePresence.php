<?php
declare(strict_types=1);

namespace Lynx;

use PDO;

/**
 * Derive live online/offline from last_seen_at + heartbeat TTL.
 *
 * Two sticky fields mislead the app/portal when Wi‑Fi drops without an LWT:
 * - devices.status sticks at "online"
 * - devices.connection_status sticks at "connected_server" (iOS home tile
 *   greens on this — not on lifecycle status)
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

    public static function isStale(mixed $lastSeenAt, ?int $nowMs = null): bool
    {
        $now = $nowMs ?? self::nowMs();
        $seen = $lastSeenAt !== null && $lastSeenAt !== '' ? (int) $lastSeenAt : null;
        return $seen === null || ($now - $seen) > self::heartbeatTtlMs();
    }

    /**
     * Effective lifecycle status. Remaps sticky "online" → "offline" when stale.
     */
    public static function effectiveStatus(string $status, mixed $lastSeenAt, ?int $nowMs = null): string
    {
        if ($status !== 'online') {
            return $status;
        }
        return self::isStale($lastSeenAt, $nowMs) ? 'offline' : 'online';
    }

    /**
     * Effective Wi‑Fi/server connection for UI badges.
     * In-progress / connected values age out to not_connected when heartbeat is stale.
     */
    public static function effectiveConnectionStatus(
        string $connectionStatus,
        mixed $lastSeenAt,
        ?int $nowMs = null
    ): string {
        $normalized = Provisioning::normalizeConnectionStatus($connectionStatus);
        $conn = $normalized ?? trim($connectionStatus);
        if ($conn === '' || $conn === 'not_connected') {
            return 'not_connected';
        }
        if (self::isStale($lastSeenAt, $nowMs)) {
            return 'not_connected';
        }
        return $conn;
    }

    /**
     * @return array{status: string, connection_status: string}
     */
    public static function effectivePair(
        string $status,
        string $connectionStatus,
        mixed $lastSeenAt,
        ?int $nowMs = null
    ): array {
        $now = $nowMs ?? self::nowMs();
        return [
            'status' => self::effectiveStatus($status, $lastSeenAt, $now),
            'connection_status' => self::effectiveConnectionStatus($connectionStatus, $lastSeenAt, $now),
        ];
    }

    /**
     * Persist sticky online / connected_* → offline / not_connected when TTL elapsed.
     *
     * @return array{status: string, connection_status: string}
     */
    public static function reconcilePair(
        PDO $pdo,
        string $deviceId,
        string $status,
        string $connectionStatus,
        mixed $lastSeenAt
    ): array {
        $pair = self::effectivePair($status, $connectionStatus, $lastSeenAt);
        $statusStale = ($status === 'online' && $pair['status'] === 'offline');
        $connRaw = trim($connectionStatus);
        $connStale = (
            $connRaw !== ''
            && $connRaw !== 'not_connected'
            && $pair['connection_status'] === 'not_connected'
        );

        if (!$statusStale && !$connStale) {
            return $pair;
        }

        $now = self::nowMs();
        try {
            if ($statusStale && $connStale) {
                $stmt = $pdo->prepare(
                    "UPDATE devices
                     SET status = CASE WHEN status = 'online' THEN 'offline' ELSE status END,
                         connection_status = 'not_connected',
                         connection_status_updated_at = :updated_at,
                         updated_at = :updated_at2
                     WHERE id = :id"
                );
                $stmt->execute([
                    ':updated_at' => $now,
                    ':updated_at2' => $now,
                    ':id' => $deviceId,
                ]);
            } elseif ($statusStale) {
                $stmt = $pdo->prepare(
                    "UPDATE devices
                     SET status = 'offline', updated_at = :updated_at
                     WHERE id = :id AND status = 'online'"
                );
                $stmt->execute([
                    ':updated_at' => $now,
                    ':id' => $deviceId,
                ]);
            } else {
                $stmt = $pdo->prepare(
                    "UPDATE devices
                     SET connection_status = 'not_connected',
                         connection_status_updated_at = :updated_at,
                         updated_at = :updated_at2
                     WHERE id = :id AND connection_status <> 'not_connected'"
                );
                $stmt->execute([
                    ':updated_at' => $now,
                    ':updated_at2' => $now,
                    ':id' => $deviceId,
                ]);
            }
            if ($stmt->rowCount() > 0) {
                Activity::log('device.offline', null, $deviceId, [
                    'via' => 'heartbeat_ttl',
                    'ttl_ms' => self::heartbeatTtlMs(),
                    'cleared_status_online' => $statusStale,
                    'cleared_connection_status' => $connStale,
                ]);
            }
        } catch (\Throwable $e) {
            // Still return effective values even if persist fails.
        }

        return $pair;
    }

    /**
     * @deprecated Prefer reconcilePair — kept for any leftover call sites.
     */
    public static function reconcile(PDO $pdo, string $deviceId, string $status, mixed $lastSeenAt): string
    {
        $pair = self::reconcilePair($pdo, $deviceId, $status, 'not_connected', $lastSeenAt);
        return $pair['status'];
    }
}
