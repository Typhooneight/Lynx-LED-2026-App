<?php
declare(strict_types=1);

namespace Lynx\Controllers;

use Lynx\Activity;
use Lynx\Auth\AuthService;
use Lynx\Auth\DeviceAuth;
use Lynx\Database;
use Lynx\DeviceTypes;
use Lynx\OtaAutoSettings;
use Lynx\Request;
use Lynx\Response;
use Lynx\SchemaPatch;
use Lynx\Uuid;
use PDO;

/**
 * GitHub Releases OTA targeting (fleet + per-device pin/hold) + auto-check policy.
 *
 * Admin/Operator sets ota_targets; optional `ota_nudge` cmds remain for force push.
 * Routine updates use device GET /api/device/ota/check (auto GitHub latest).
 */
final class AdminOtaController
{
    private const NUDGE_TTL_MS = 3_600_000;
    private const SHA256_RE = '/^[a-f0-9]{64}$/';
    private const HTTPS_RE = '/^https:\/\//i';

    /** GET /api/admin/ota/targets — active fleets + device pins/holds (+ optional history). */
    public static function listTargets(): void
    {
        self::ensureDb();
        SchemaPatch::ensureOtaAutoColumns();
        AuthService::requireUser(['administrator', 'operator']);

        $includeInactive = isset($_GET['include_inactive'])
            && in_array((string) $_GET['include_inactive'], ['1', 'true', 'yes'], true);

        $pdo = Database::pdo();
        $sql = 'SELECT t.id, t.scope, t.mode, t.device_id, t.device_type, t.release_tag, t.version,
                       t.manifest_url, t.artifact_url, t.sha256, t.min_hw,
                       t.set_by_user_id, t.set_at, t.is_active,
                       d.serial AS device_serial, d.display_name AS device_display_name,
                       d.firmware_version AS device_firmware_version, d.status AS device_status,
                       d.device_type AS device_row_type,
                       u.email AS set_by_email
                FROM ota_targets t
                LEFT JOIN devices d ON d.id = t.device_id
                LEFT JOIN users u ON u.id = t.set_by_user_id';
        if (!$includeInactive) {
            $sql .= ' WHERE t.is_active = 1';
        }
        $sql .= ' ORDER BY t.scope ASC, t.device_type ASC, t.set_at DESC';

        $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $targets = array_map([self::class, 'publicTarget'], $rows);

        $fleets = [];
        $devices = [];
        $holds = [];
        foreach ($targets as $t) {
            if (!$t['is_active']) {
                continue;
            }
            if (($t['mode'] ?? 'target') === 'hold') {
                $holds[] = $t;
            }
            if ($t['scope'] === 'fleet') {
                $fleets[] = $t;
            } elseif ($t['scope'] === 'device') {
                $devices[] = $t;
            }
        }

        // Backward-compatible single fleet (prefer lynx_led, else first).
        $fleet = null;
        foreach ($fleets as $f) {
            if (($f['device_type'] ?? '') === 'lynx_led') {
                $fleet = $f;
                break;
            }
        }
        if ($fleet === null && $fleets !== []) {
            $fleet = $fleets[0];
        }

        Response::json([
            'fleet' => $fleet,
            'fleets' => $fleets,
            'devices' => $devices,
            'holds' => $holds,
            'targets' => $targets,
            'auto' => OtaAutoSettings::get(),
        ]);
    }

    /** GET /api/admin/ota/auto — global auto-check policy. */
    public static function getAuto(): void
    {
        self::ensureDb();
        AuthService::requireUser(['administrator', 'operator']);
        Response::json(['ok' => true, 'auto' => OtaAutoSettings::get()]);
    }

    /**
     * PUT/POST /api/admin/ota/auto
     * Body: enabled?, allow_prerelease?, min_interval_ms?, github_cache_ttl_ms?
     */
    public static function putAuto(): void
    {
        self::ensureDb();
        $auth = AuthService::requireUser(['administrator', 'operator']);
        $body = Request::jsonBody();
        $auto = OtaAutoSettings::put($body, $auth['user']['id']);
        Activity::log('ota.auto_policy', $auth['user']['id'], null, $auto);
        Response::json(['ok' => true, 'auto' => $auto]);
    }

    /**
     * POST /api/admin/ota/targets
     * Body: scope=fleet|device, mode=target|hold, device_type? (fleet),
     *       release_tag, version, manifest_url?, artifact_url?,
     *       sha256?, min_hw?, device_id? (required for device), nudge?=true
     */
    public static function setTarget(): void
    {
        self::ensureDb();
        SchemaPatch::ensureDeviceType();
        SchemaPatch::ensureOtaAutoColumns();
        $auth = AuthService::requireUser(['administrator', 'operator']);
        $body = Request::jsonBody();

        $scope = isset($body['scope']) ? strtolower(trim((string) $body['scope'])) : '';
        if (!in_array($scope, ['fleet', 'device'], true)) {
            Response::error('invalid_scope', 'scope must be fleet or device', 400);
        }

        $mode = isset($body['mode']) ? strtolower(trim((string) $body['mode'])) : 'target';
        if (!in_array($mode, ['target', 'hold'], true)) {
            Response::error('invalid_mode', 'mode must be target or hold', 400);
        }

        $deviceId = null;
        $deviceType = null;
        if ($scope === 'device') {
            $rawId = isset($body['device_id']) ? strtolower(trim((string) $body['device_id'])) : '';
            if ($rawId === '' || !DeviceAuth::isUuid($rawId)) {
                Response::error('invalid_device_id', 'device_id UUID required for device scope', 400);
            }
            $deviceId = $rawId;
        } else {
            $rawType = isset($body['device_type']) ? strtolower(trim((string) $body['device_type'])) : 'lynx_led';
            if ($rawType === '') {
                $rawType = 'lynx_led';
            }
            if (!in_array($rawType, DeviceTypes::known(), true)) {
                Response::error(
                    'invalid_device_type',
                    'device_type must be a known product key',
                    400
                );
            }
            $deviceType = $rawType;
        }

        if ($mode === 'hold') {
            $releaseTag = isset($body['release_tag']) ? trim((string) $body['release_tag']) : 'hold';
            $version = isset($body['version']) ? trim((string) $body['version']) : 'hold';
            if ($releaseTag === '') {
                $releaseTag = 'hold';
            }
            if ($version === '') {
                $version = 'hold';
            }
            $manifestUrl = null;
            $artifactUrl = null;
            $sha256 = null;
            $minHw = null;
            $nudge = false;
        } else {
            $releaseTag = isset($body['release_tag']) ? trim((string) $body['release_tag']) : '';
            $version = isset($body['version']) ? trim((string) $body['version']) : '';
            $manifestUrl = self::optionalHttps($body['manifest_url'] ?? null, 'manifest_url');
            $artifactUrl = self::optionalHttps($body['artifact_url'] ?? null, 'artifact_url');
            $sha256 = self::optionalSha256($body['sha256'] ?? null);
            $minHw = isset($body['min_hw']) ? trim((string) $body['min_hw']) : null;
            if ($minHw === '') {
                $minHw = null;
            }
            if ($minHw !== null && strlen($minHw) > 64) {
                Response::error('invalid_min_hw', 'min_hw too long', 400);
            }

            if ($releaseTag === '' || strlen($releaseTag) > 64) {
                Response::error('invalid_release_tag', 'release_tag is required (max 64)', 400);
            }
            if ($version === '') {
                $version = ltrim($releaseTag, 'vV');
            }
            if ($version === '' || strlen($version) > 32) {
                Response::error('invalid_version', 'version is required (max 32)', 400);
            }

            $nudge = !isset($body['nudge']) || self::truthy($body['nudge']);

            if ($manifestUrl !== null && ($artifactUrl === null || $sha256 === null)) {
                $fetched = self::fetchManifest($manifestUrl);
                if ($fetched !== null) {
                    if ($artifactUrl === null && isset($fetched['url'])) {
                        $artifactUrl = self::optionalHttps($fetched['url'], 'manifest.url');
                    }
                    if ($sha256 === null && isset($fetched['sha256'])) {
                        $sha256 = self::optionalSha256($fetched['sha256']);
                    }
                    if (isset($fetched['version']) && is_string($fetched['version']) && trim($fetched['version']) !== '') {
                        if (!isset($body['version']) || trim((string) $body['version']) === '') {
                            $version = substr(trim($fetched['version']), 0, 32);
                        }
                    }
                    if ($minHw === null && isset($fetched['min_hw']) && is_string($fetched['min_hw'])) {
                        $mh = trim($fetched['min_hw']);
                        $minHw = $mh !== '' ? substr($mh, 0, 64) : null;
                    }
                }
            }

            if ($nudge && ($artifactUrl === null || $sha256 === null)) {
                Response::error(
                    'missing_artifact',
                    'artifact_url and sha256 are required to nudge (provide them or a resolvable manifest_url)',
                    400
                );
            }
        }

        if (strlen($releaseTag) > 64) {
            Response::error('invalid_release_tag', 'release_tag too long', 400);
        }
        if (strlen($version) > 32) {
            Response::error('invalid_version', 'version too long', 400);
        }

        $pdo = Database::pdo();

        if ($scope === 'device') {
            $dev = $pdo->prepare(
                'SELECT id, serial, status, device_type FROM devices WHERE id = :id LIMIT 1'
            );
            $dev->execute([':id' => $deviceId]);
            $device = $dev->fetch(PDO::FETCH_ASSOC);
            if ($device === false) {
                Response::error('not_found', 'Device not found', 404);
            }
            if (in_array((string) $device['status'], ['revoked', 'retired'], true)) {
                Response::error('conflict', 'Device is ' . $device['status'], 409);
            }
            $deviceType = strtolower(trim((string) ($device['device_type'] ?? 'lynx_led')));
            if ($deviceType === '') {
                $deviceType = 'lynx_led';
            }
        }

        $now = self::nowMs();
        $targetId = Uuid::v4();

        $pdo->beginTransaction();
        try {
            if ($scope === 'fleet') {
                $deact = $pdo->prepare(
                    "UPDATE ota_targets SET is_active = 0
                     WHERE scope = 'fleet' AND is_active = 1
                       AND (
                         device_type = :device_type
                         OR (:device_type = 'lynx_led' AND (device_type IS NULL OR device_type = ''))
                       )"
                );
                $deact->execute([':device_type' => $deviceType]);
            } else {
                $deact = $pdo->prepare(
                    "UPDATE ota_targets SET is_active = 0
                     WHERE scope = 'device' AND device_id = :device_id AND is_active = 1"
                );
                $deact->execute([':device_id' => $deviceId]);
            }

            $ins = $pdo->prepare(
                'INSERT INTO ota_targets
                    (id, scope, mode, device_id, device_type, release_tag, version, manifest_url, artifact_url,
                     sha256, min_hw, set_by_user_id, set_at, is_active)
                 VALUES
                    (:id, :scope, :mode, :device_id, :device_type, :release_tag, :version, :manifest_url, :artifact_url,
                     :sha256, :min_hw, :set_by_user_id, :set_at, 1)'
            );
            $ins->execute([
                ':id' => $targetId,
                ':scope' => $scope,
                ':mode' => $mode,
                ':device_id' => $deviceId,
                ':device_type' => $deviceType,
                ':release_tag' => $releaseTag,
                ':version' => $version,
                ':manifest_url' => $manifestUrl,
                ':artifact_url' => $artifactUrl,
                ':sha256' => $sha256,
                ':min_hw' => $minHw,
                ':set_by_user_id' => $auth['user']['id'],
                ':set_at' => $now,
            ]);

            $nudged = [];
            if ($mode === 'target' && $nudge && $artifactUrl !== null && $sha256 !== null) {
                $nudged = self::enqueueNudges(
                    $pdo,
                    $scope,
                    $deviceId,
                    $deviceType,
                    $version,
                    $artifactUrl,
                    $sha256,
                    $minHw,
                    $auth['user']['id']
                );
            }

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        Activity::log('ota.target_set', $auth['user']['id'], $deviceId, [
            'target_id' => $targetId,
            'scope' => $scope,
            'mode' => $mode,
            'device_type' => $deviceType,
            'release_tag' => $releaseTag,
            'version' => $version,
            'nudge_count' => count($nudged),
        ]);

        $row = self::loadTarget($pdo, $targetId);
        Response::json([
            'ok' => true,
            'target' => $row !== null ? self::publicTarget($row) : null,
            'nudged' => $nudged,
        ], 201);
    }

    /** POST /api/admin/ota/targets/{target_id}/nudge — re-enqueue ota_nudge for this target. */
    public static function nudgeTarget(): void
    {
        self::ensureDb();
        SchemaPatch::ensureOtaAutoColumns();
        $auth = AuthService::requireUser(['administrator', 'operator']);
        $targetId = self::routeTargetId();

        $pdo = Database::pdo();
        $row = self::loadTarget($pdo, $targetId);
        if ($row === null) {
            Response::error('not_found', 'OTA target not found', 404);
        }
        if (!(int) $row['is_active']) {
            Response::error('conflict', 'OTA target is inactive', 409);
        }
        if (($row['mode'] ?? 'target') === 'hold') {
            Response::error('conflict', 'Cannot nudge a hold target', 409);
        }

        $artifactUrl = $row['artifact_url'] !== null ? (string) $row['artifact_url'] : null;
        $sha256 = $row['sha256'] !== null ? (string) $row['sha256'] : null;
        $manifestUrl = $row['manifest_url'] !== null ? (string) $row['manifest_url'] : null;
        $version = (string) $row['version'];
        $minHw = $row['min_hw'] !== null ? (string) $row['min_hw'] : null;

        if (($artifactUrl === null || $sha256 === null) && $manifestUrl !== null) {
            $fetched = self::fetchManifest($manifestUrl);
            if ($fetched !== null) {
                if ($artifactUrl === null && isset($fetched['url'])) {
                    $artifactUrl = self::optionalHttps($fetched['url'], 'manifest.url');
                }
                if ($sha256 === null && isset($fetched['sha256'])) {
                    $sha256 = self::optionalSha256($fetched['sha256']);
                }
            }
            if ($artifactUrl !== null || $sha256 !== null) {
                $upd = $pdo->prepare(
                    'UPDATE ota_targets
                     SET artifact_url = COALESCE(:artifact_url, artifact_url),
                         sha256 = COALESCE(:sha256, sha256)
                     WHERE id = :id'
                );
                $upd->execute([
                    ':artifact_url' => $artifactUrl,
                    ':sha256' => $sha256,
                    ':id' => $targetId,
                ]);
            }
        }

        if ($artifactUrl === null || $sha256 === null) {
            Response::error(
                'missing_artifact',
                'artifact_url and sha256 required to nudge',
                400
            );
        }

        $scope = (string) $row['scope'];
        $deviceId = $row['device_id'] !== null ? (string) $row['device_id'] : null;
        $deviceType = $row['device_type'] !== null ? (string) $row['device_type'] : null;
        $nudged = self::enqueueNudges(
            $pdo,
            $scope,
            $deviceId,
            $deviceType,
            $version,
            $artifactUrl,
            $sha256,
            $minHw,
            $auth['user']['id']
        );

        Activity::log('ota.nudge', $auth['user']['id'], $deviceId, [
            'target_id' => $targetId,
            'scope' => $scope,
            'nudge_count' => count($nudged),
        ]);

        Response::json([
            'ok' => true,
            'target_id' => $targetId,
            'nudged' => $nudged,
        ]);
    }

    /** POST /api/admin/ota/targets/{target_id}/deactivate */
    public static function deactivateTarget(): void
    {
        self::ensureDb();
        SchemaPatch::ensureOtaAutoColumns();
        $auth = AuthService::requireUser(['administrator', 'operator']);
        $targetId = self::routeTargetId();

        $pdo = Database::pdo();
        $row = self::loadTarget($pdo, $targetId);
        if ($row === null) {
            Response::error('not_found', 'OTA target not found', 404);
        }

        $upd = $pdo->prepare('UPDATE ota_targets SET is_active = 0 WHERE id = :id');
        $upd->execute([':id' => $targetId]);

        Activity::log('ota.target_deactivated', $auth['user']['id'], $row['device_id'] ?? null, [
            'target_id' => $targetId,
            'scope' => $row['scope'],
            'mode' => $row['mode'] ?? 'target',
        ]);

        Response::json(['ok' => true, 'target_id' => $targetId, 'is_active' => false]);
    }

    /**
     * @return list<array{device_id: string, cmd_id: string, serial?: string}>
     */
    private static function enqueueNudges(
        PDO $pdo,
        string $scope,
        ?string $deviceId,
        ?string $deviceType,
        string $version,
        string $artifactUrl,
        string $sha256,
        ?string $minHw,
        string $actorUserId
    ): array {
        /** @var array<string, string|null> $targets id => serial */
        $targets = [];
        if ($scope === 'device' && $deviceId !== null) {
            $serialStmt = $pdo->prepare('SELECT serial FROM devices WHERE id = :id LIMIT 1');
            $serialStmt->execute([':id' => $deviceId]);
            $serial = $serialStmt->fetchColumn();
            $targets[$deviceId] = $serial !== false ? (string) $serial : null;
        } else {
            // Fleet nudge: matching device_type, no active per-device pin/hold.
            $type = $deviceType !== null && $deviceType !== '' ? $deviceType : 'lynx_led';
            $sql = "SELECT d.id, d.serial
                    FROM devices d
                    WHERE d.status NOT IN ('revoked', 'retired', 'pre_provisioned')
                      AND d.device_type = :device_type
                      AND NOT EXISTS (
                        SELECT 1 FROM ota_targets t
                        WHERE t.scope = 'device' AND t.is_active = 1 AND t.device_id = d.id
                      )";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([':device_type' => $type]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $targets[(string) $r['id']] = (string) $r['serial'];
            }
        }

        $payload = [
            'version' => $version,
            'url' => $artifactUrl,
            'sha256' => $sha256,
        ];
        if ($minHw !== null) {
            $payload['min_hw'] = $minHw;
        }
        $payloadJson = json_encode([
            'op' => 'ota_nudge',
            'payload' => $payload,
        ], JSON_UNESCAPED_SLASHES);

        $now = self::nowMs();
        $expiresAt = $now + self::NUDGE_TTL_MS;
        $ins = $pdo->prepare(
            'INSERT INTO device_command_queue
                (id, device_id, payload_json, created_at, expires_at, delivered_at, acked_at)
             VALUES
                (:id, :device_id, :payload_json, :created_at, :expires_at, NULL, NULL)'
        );

        $nudged = [];
        foreach ($targets as $id => $serial) {
            $cmdId = Uuid::v4();
            $ins->execute([
                ':id' => $cmdId,
                ':device_id' => $id,
                ':payload_json' => $payloadJson,
                ':created_at' => $now,
                ':expires_at' => $expiresAt,
            ]);
            Activity::log('device.cmd_enqueued', $actorUserId, $id, [
                'cmd_id' => $cmdId,
                'op' => 'ota_nudge',
                'via' => 'ota_target',
            ]);
            $entry = ['device_id' => $id, 'cmd_id' => $cmdId];
            if (is_string($serial) && $serial !== '') {
                $entry['serial'] = $serial;
            }
            $nudged[] = $entry;
        }

        return $nudged;
    }

    /** @return array<string, mixed>|null */
    private static function loadTarget(PDO $pdo, string $id): ?array
    {
        $stmt = $pdo->prepare(
            'SELECT t.id, t.scope, t.mode, t.device_id, t.device_type, t.release_tag, t.version,
                    t.manifest_url, t.artifact_url, t.sha256, t.min_hw,
                    t.set_by_user_id, t.set_at, t.is_active,
                    d.serial AS device_serial, d.display_name AS device_display_name,
                    d.firmware_version AS device_firmware_version, d.status AS device_status,
                    d.device_type AS device_row_type,
                    u.email AS set_by_email
             FROM ota_targets t
             LEFT JOIN devices d ON d.id = t.device_id
             LEFT JOIN users u ON u.id = t.set_by_user_id
             WHERE t.id = :id
             LIMIT 1'
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** @param array<string, mixed> $row */
    private static function publicTarget(array $row): array
    {
        $deviceType = $row['device_type'] ?? null;
        if (($deviceType === null || $deviceType === '') && isset($row['device_row_type'])) {
            $deviceType = $row['device_row_type'];
        }
        return [
            'id' => $row['id'],
            'scope' => $row['scope'],
            'mode' => $row['mode'] ?? 'target',
            'device_id' => $row['device_id'],
            'device_type' => $deviceType,
            'device_serial' => $row['device_serial'] ?? null,
            'device_display_name' => $row['device_display_name'] ?? null,
            'device_firmware_version' => $row['device_firmware_version'] ?? null,
            'device_status' => $row['device_status'] ?? null,
            'release_tag' => $row['release_tag'],
            'version' => $row['version'],
            'manifest_url' => $row['manifest_url'],
            'artifact_url' => $row['artifact_url'],
            'sha256' => $row['sha256'],
            'min_hw' => $row['min_hw'],
            'set_by_user_id' => $row['set_by_user_id'],
            'set_by_email' => $row['set_by_email'] ?? null,
            'set_at' => isset($row['set_at']) ? (int) $row['set_at'] : null,
            'is_active' => (bool) ((int) ($row['is_active'] ?? 0)),
        ];
    }

    /** @return array<string, mixed>|null */
    private static function fetchManifest(string $url): ?array
    {
        if (!preg_match(self::HTTPS_RE, $url)) {
            return null;
        }
        if (!function_exists('curl_init')) {
            $ctx = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    'timeout' => 8,
                    'header' => "Accept: application/json\r\nUser-Agent: LynxLED-AceHost/1.0\r\n",
                ],
                'ssl' => [
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                ],
            ]);
            $raw = @file_get_contents($url, false, $ctx);
            if ($raw === false || $raw === '') {
                return null;
            }
            $decoded = json_decode($raw, true);
            return is_array($decoded) ? $decoded : null;
        }

        $ch = curl_init($url);
        if ($ch === false) {
            return null;
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'User-Agent: LynxLED-AceHost/1.0'],
        ]);
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($raw === false || $code < 200 || $code >= 300) {
            return null;
        }
        $decoded = json_decode((string) $raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    private static function optionalHttps(mixed $value, string $field): ?string
    {
        if ($value === null) {
            return null;
        }
        $url = trim((string) $value);
        if ($url === '') {
            return null;
        }
        if (strlen($url) > 512) {
            Response::error('invalid_' . $field, $field . ' too long', 400);
        }
        if (!preg_match(self::HTTPS_RE, $url)) {
            Response::error('invalid_' . $field, $field . ' must be an https:// URL', 400);
        }
        return $url;
    }

    private static function optionalSha256(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $sha = strtolower(trim((string) $value));
        if ($sha === '') {
            return null;
        }
        if (!preg_match(self::SHA256_RE, $sha)) {
            Response::error('invalid_sha256', 'sha256 must be 64 lowercase hex chars', 400);
        }
        return $sha;
    }

    private static function truthy(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (int) $value !== 0;
        }
        $s = strtolower(trim((string) $value));
        return in_array($s, ['1', 'true', 'yes', 'on'], true);
    }

    private static function routeTargetId(): string
    {
        $id = Request::routeParam('target_id');
        if ($id === null || !DeviceAuth::isUuid($id)) {
            Response::error('invalid_target_id', 'target_id path must be a UUID', 400);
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
