<?php
declare(strict_types=1);

namespace Lynx\Controllers;

use Lynx\Auth\DeviceAuth;
use Lynx\Database;
use Lynx\FirmwareReposStore;
use Lynx\FirmwareReleaseResolver;
use Lynx\OtaAutoSettings;
use Lynx\SchemaPatch;
use Lynx\Response;
use PDO;

/**
 * Device-facing auto OTA check — contract for LED/PoolMan firmware (LL-48).
 *
 * GET /api/device/ota/check (device Bearer + X-Device-Id)
 *
 * Response (v1):
 *   {
 *     "v": 1,
 *     "policy": "auto"|"hold"|"force",
 *     "hold": bool?,
 *     "firmware_repo": "owner/repo"?,
 *     "target": null | { "version","url","sha256","min_hw"? },
 *     "check_after_s": number?
 *   }
 *
 * Resolution: device pin/hold → fleet pin/hold for device_type → latest stable
 * GitHub Release for that product’s firmware_repo (HTTPS + sha256 via manifest).
 */
final class DeviceOtaController
{
    /** Connection states where OTA must not run (SoftAP / offline / mid-provision). */
    private const UNSAFE_CONNECTION = [
        'softap_active',
        'not_connected',
        'connecting_wifi',
    ];

    /** GET /api/device/ota/check */
    public static function check(): void
    {
        self::ensureDb();
        SchemaPatch::ensureDeviceType();
        SchemaPatch::ensureConnectionStatus();
        SchemaPatch::ensureOtaAutoColumns();

        $device = DeviceAuth::requireDevice();
        $pdo = Database::pdo();

        $stmt = $pdo->prepare(
            'SELECT id, serial, device_type, status, connection_status, firmware_version,
                    hw_revision, last_ota_check_at
             FROM devices WHERE id = :id LIMIT 1'
        );
        $stmt->execute([':id' => $device['id']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            Response::error('not_found', 'Device not found', 404);
        }

        $deviceType = strtolower(trim((string) ($row['device_type'] ?? 'lynx_led')));
        if ($deviceType === '') {
            $deviceType = 'lynx_led';
        }
        $connectionStatus = strtolower(trim((string) ($row['connection_status'] ?? 'not_connected')));
        $currentVersion = isset($_GET['current'])
            ? trim((string) $_GET['current'])
            : trim((string) ($row['firmware_version'] ?? ''));
        $auto = OtaAutoSettings::get();
        $minIntervalMs = $auto['min_interval_ms'];
        $now = self::nowMs();
        $lastCheck = isset($row['last_ota_check_at']) && $row['last_ota_check_at'] !== null
            ? (int) $row['last_ota_check_at']
            : null;

        $checkAfterMs = $minIntervalMs;
        if ($lastCheck !== null && ($now - $lastCheck) < $minIntervalMs) {
            $checkAfterMs = max(60_000, $minIntervalMs - ($now - $lastCheck));
        }

        $firmwareRepo = self::firmwareRepoFullName($deviceType);
        $base = self::wireBase($deviceType, $firmwareRepo, $checkAfterMs, (string) $row['id'], $currentVersion, $connectionStatus);

        // SoftAP / offline-safe: hold so firmware does not GitHub-fallback while provisioning.
        if (in_array($connectionStatus, self::UNSAFE_CONNECTION, true)) {
            self::touchCheckAt($pdo, (string) $row['id'], $now);
            Response::json(array_merge($base, [
                'policy' => 'hold',
                'hold' => true,
                'target' => null,
                'skip_reason' => $connectionStatus === 'softap_active' ? 'softap_active' : 'offline_or_provisioning',
            ]));
        }

        // 1) Active per-device pin / hold wins.
        $deviceTarget = self::loadActiveTarget($pdo, 'device', (string) $row['id'], null);
        if ($deviceTarget !== null) {
            self::touchCheckAt($pdo, (string) $row['id'], $now);
            Response::json(self::respondForAdminTarget($base, $deviceTarget));
        }

        // 2) Active fleet pin / hold for this device_type.
        $fleetTarget = self::loadActiveTarget($pdo, 'fleet', null, $deviceType);
        if ($fleetTarget === null && $deviceType === 'lynx_led') {
            $fleetTarget = self::loadActiveTarget($pdo, 'fleet', null, null);
        }
        if ($fleetTarget !== null) {
            self::touchCheckAt($pdo, (string) $row['id'], $now);
            Response::json(self::respondForAdminTarget($base, $fleetTarget));
        }

        // 3) Global auto disabled → hold (Ace Host reachable ⇒ no GitHub fallback).
        if (!$auto['enabled']) {
            self::touchCheckAt($pdo, (string) $row['id'], $now);
            Response::json(array_merge($base, [
                'policy' => 'hold',
                'hold' => true,
                'target' => null,
                'skip_reason' => 'auto_disabled',
            ]));
        }

        // 4) Auto: latest stable GitHub Release for this product firmware_repo.
        $latest = FirmwareReleaseResolver::latestForDeviceType(
            $deviceType,
            $auto['allow_prerelease']
        );
        self::touchCheckAt($pdo, (string) $row['id'], $now);

        if (empty($latest['ok'])) {
            // policy auto + null target → firmware may GitHub-fallback (public repos).
            Response::json(array_merge($base, [
                'policy' => 'auto',
                'hold' => false,
                'target' => null,
                'skip_reason' => (string) ($latest['error'] ?? 'no_release'),
                'github_authenticated' => !empty($latest['github_authenticated']),
                'message' => $latest['message'] ?? null,
            ]));
        }

        $target = self::slimTarget(
            (string) $latest['version'],
            (string) $latest['url'],
            (string) $latest['sha256'],
            isset($latest['min_hw']) && is_string($latest['min_hw']) ? $latest['min_hw'] : null
        );

        Response::json(array_merge($base, [
            'policy' => 'auto',
            'hold' => false,
            'target' => $target,
            'skip_reason' => null,
            'github_authenticated' => !empty($latest['github_authenticated']),
            // Extra diagnostics (ignored by firmware):
            'update_available' => $currentVersion === ''
                || FirmwareReleaseResolver::compareVersions((string) $latest['version'], $currentVersion) > 0,
            'release_tag' => $latest['release_tag'] ?? null,
        ]));
    }

    /**
     * @param array<string, mixed> $base
     * @param array<string, mixed> $row ota_targets row
     * @return array<string, mixed>
     */
    private static function respondForAdminTarget(array $base, array $row): array
    {
        $mode = (string) ($row['mode'] ?? 'target');
        if ($mode === 'hold') {
            return array_merge($base, [
                'policy' => 'hold',
                'hold' => true,
                'target' => null,
                'skip_reason' => 'hold',
                'target_id' => $row['id'] ?? null,
            ]);
        }

        $artifact = $row['artifact_url'] !== null ? (string) $row['artifact_url'] : '';
        $sha = $row['sha256'] !== null ? (string) $row['sha256'] : '';
        $version = (string) ($row['version'] ?? '');
        $minHw = $row['min_hw'] !== null ? (string) $row['min_hw'] : null;

        // Force/pin: always policy=force so firmware applies even if not newer.
        if ($artifact === '' || $sha === '' || $version === '') {
            return array_merge($base, [
                'policy' => 'force',
                'hold' => false,
                'target' => null,
                'skip_reason' => 'missing_artifact',
                'target_id' => $row['id'] ?? null,
            ]);
        }

        return array_merge($base, [
            'policy' => 'force',
            'hold' => false,
            'target' => self::slimTarget($version, $artifact, $sha, $minHw),
            'skip_reason' => null,
            'target_id' => $row['id'] ?? null,
        ]);
    }

    /**
     * @return array{version: string, url: string, sha256: string, min_hw?: string}
     */
    private static function slimTarget(string $version, string $url, string $sha256, ?string $minHw): array
    {
        $out = [
            'version' => $version,
            'url' => $url,
            'sha256' => strtolower($sha256),
        ];
        if ($minHw !== null && trim($minHw) !== '') {
            $out['min_hw'] = trim($minHw);
        }
        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private static function wireBase(
        string $deviceType,
        ?string $firmwareRepo,
        int $checkAfterMs,
        string $deviceId,
        string $currentVersion,
        string $connectionStatus
    ): array {
        return [
            'v' => 1,
            'ok' => true,
            'policy' => 'auto',
            'hold' => false,
            'firmware_repo' => $firmwareRepo,
            'target' => null,
            'check_after_s' => (int) max(60, (int) ceil($checkAfterMs / 1000)),
            // Diagnostics / admin tools (firmware ignores unknown keys):
            'device_id' => $deviceId,
            'device_type' => $deviceType,
            'current_version' => $currentVersion !== '' ? $currentVersion : null,
            'connection_status' => $connectionStatus,
            'check_after_ms' => $checkAfterMs,
        ];
    }

    private static function firmwareRepoFullName(string $deviceType): ?string
    {
        $meta = FirmwareReposStore::get($deviceType);
        if ($meta === null) {
            return null;
        }
        $owner = trim((string) ($meta['github_owner'] ?? ''));
        $repo = trim((string) ($meta['github_repo'] ?? ''));
        if ($owner === '' || $repo === '') {
            return null;
        }
        return $owner . '/' . $repo;
    }

    /** @return array<string, mixed>|null */
    private static function loadActiveTarget(
        PDO $pdo,
        string $scope,
        ?string $deviceId,
        ?string $deviceType
    ): ?array {
        if ($scope === 'device' && $deviceId !== null) {
            $stmt = $pdo->prepare(
                "SELECT id, scope, mode, device_id, device_type, release_tag, version,
                        manifest_url, artifact_url, sha256, min_hw, is_active
                 FROM ota_targets
                 WHERE scope = 'device' AND is_active = 1 AND device_id = :device_id
                 LIMIT 1"
            );
            $stmt->execute([':device_id' => $deviceId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return $row === false ? null : $row;
        }

        if ($deviceType === null) {
            $stmt = $pdo->query(
                "SELECT id, scope, mode, device_id, device_type, release_tag, version,
                        manifest_url, artifact_url, sha256, min_hw, is_active
                 FROM ota_targets
                 WHERE scope = 'fleet' AND is_active = 1
                   AND (device_type IS NULL OR device_type = '')
                 ORDER BY set_at DESC
                 LIMIT 1"
            );
            $row = $stmt !== false ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
            return $row === false ? null : $row;
        }

        $stmt = $pdo->prepare(
            "SELECT id, scope, mode, device_id, device_type, release_tag, version,
                    manifest_url, artifact_url, sha256, min_hw, is_active
             FROM ota_targets
             WHERE scope = 'fleet' AND is_active = 1 AND device_type = :device_type
             ORDER BY set_at DESC
             LIMIT 1"
        );
        $stmt->execute([':device_type' => $deviceType]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    private static function touchCheckAt(PDO $pdo, string $deviceId, int $now): void
    {
        try {
            $upd = $pdo->prepare('UPDATE devices SET last_ota_check_at = :ts WHERE id = :id');
            $upd->execute([':ts' => $now, ':id' => $deviceId]);
        } catch (\Throwable) {
            // Column may not exist yet if SchemaPatch failed; ignore.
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
