<?php
declare(strict_types=1);

namespace Lynx;

use PDO;
use Throwable;

/**
 * Resolve latest GitHub Release firmware for a device_type (USB flash + auto OTA).
 * Uses firmware.github_token from config when set (private repos). Caches in app_settings.
 */
final class FirmwareReleaseResolver
{
    private const CACHE_KEY_PREFIX = 'ota.release_cache.';
    private const SHA256_RE = '/^[a-f0-9]{64}$/';
    private const HTTPS_RE = '/^https:\/\//i';

    /**
     * Latest usable OTA candidate for device_type (stable preferred unless allow_prerelease).
     *
     * @return array{
     *   ok: bool,
     *   device_type: string,
     *   release_tag?: string,
     *   version?: string,
     *   url?: string,
     *   sha256?: string,
     *   min_hw?: string|null,
     *   prerelease?: bool,
     *   manifest_url?: string|null,
     *   cached?: bool,
     *   github_authenticated?: bool,
     *   github_status?: int|null,
     *   error?: string,
     *   message?: string
     * }
     */
    public static function latestForDeviceType(string $deviceType, bool $allowPrerelease = false): array
    {
        $deviceType = strtolower(trim($deviceType));
        $meta = FirmwareReposStore::get($deviceType);
        if ($meta === null) {
            return [
                'ok' => false,
                'device_type' => $deviceType,
                'error' => 'unknown_device_type',
                'message' => 'No firmware repository configured for device_type',
                'github_authenticated' => self::githubToken() !== null,
            ];
        }

        $ttlMs = (int) Config::get('ota.github_cache_ttl_ms', 3_600_000);
        if ($ttlMs < 60_000) {
            $ttlMs = 60_000;
        }

        $cached = self::readCache($deviceType);
        $now = self::nowMs();
        if (
            $cached !== null
            && isset($cached['fetched_at'], $cached['payload'])
            && is_array($cached['payload'])
            && ($now - (int) $cached['fetched_at']) < $ttlMs
        ) {
            $payload = $cached['payload'];
            $payload['cached'] = true;
            $payload['github_authenticated'] = self::githubToken() !== null;
            if (!$allowPrerelease && !empty($payload['prerelease'])) {
                // Stale cache may be prerelease-only; fall through to refresh.
            } else {
                return $payload;
            }
        }

        $owner = (string) $meta['github_owner'];
        $repo = (string) $meta['github_repo'];
        $binPrefix = (string) $meta['bin_prefix'];
        $url = sprintf(
            'https://api.github.com/repos/%s/%s/releases?per_page=20',
            rawurlencode($owner),
            rawurlencode($repo)
        );
        $fetched = self::httpGetJsonList($url);
        $hasToken = self::githubToken() !== null;

        if ($fetched['list'] === null) {
            $result = [
                'ok' => false,
                'device_type' => $deviceType,
                'error' => 'github_unreachable',
                'message' => $hasToken
                    ? 'GitHub Releases request failed (check token scopes / network)'
                    : 'Firmware repo unreachable without firmware.github_token (private repos need contents:read)',
                'github_authenticated' => $hasToken,
                'github_status' => $fetched['status'],
                'cached' => false,
            ];
            // Keep last good cache if present.
            if ($cached !== null && is_array($cached['payload'] ?? null) && !empty($cached['payload']['ok'])) {
                $payload = $cached['payload'];
                $payload['cached'] = true;
                $payload['stale'] = true;
                $payload['github_authenticated'] = $hasToken;
                return $payload;
            }
            return $result;
        }

        $picked = self::pickLatestRelease($fetched['list'], $binPrefix, $allowPrerelease);
        if ($picked === null) {
            return [
                'ok' => false,
                'device_type' => $deviceType,
                'error' => 'no_release',
                'message' => sprintf('No GitHub Release assets matching %s*.bin', $binPrefix),
                'github_authenticated' => $hasToken,
                'github_status' => $fetched['status'],
                'cached' => false,
            ];
        }

        $version = $picked['version'];
        $artifactUrl = $picked['bin_url'];
        $sha256 = null;
        $minHw = null;
        $manifestUrl = $picked['manifest_url'];

        if ($manifestUrl !== null) {
            $manifest = self::fetchManifest($manifestUrl);
            if ($manifest !== null) {
                if (isset($manifest['version']) && is_string($manifest['version']) && trim($manifest['version']) !== '') {
                    $version = substr(trim($manifest['version']), 0, 32);
                }
                if (isset($manifest['url']) && is_string($manifest['url'])) {
                    $u = trim($manifest['url']);
                    if ($u !== '' && preg_match(self::HTTPS_RE, $u)) {
                        $artifactUrl = substr($u, 0, 512);
                    }
                }
                if (isset($manifest['sha256'])) {
                    $sha = strtolower(trim((string) $manifest['sha256']));
                    if (preg_match(self::SHA256_RE, $sha)) {
                        $sha256 = $sha;
                    }
                }
                if (isset($manifest['min_hw']) && is_string($manifest['min_hw'])) {
                    $mh = trim($manifest['min_hw']);
                    $minHw = $mh !== '' ? substr($mh, 0, 64) : null;
                }
            }
        }

        if ($sha256 === null || $artifactUrl === '') {
            return [
                'ok' => false,
                'device_type' => $deviceType,
                'error' => 'missing_manifest',
                'message' => 'Release needs manifest.json with https url + sha256 for auto OTA',
                'release_tag' => $picked['tag'],
                'version' => $version,
                'manifest_url' => $manifestUrl,
                'github_authenticated' => $hasToken,
                'github_status' => $fetched['status'],
                'cached' => false,
            ];
        }

        $payload = [
            'ok' => true,
            'device_type' => $deviceType,
            'release_tag' => $picked['tag'],
            'version' => $version,
            'url' => $artifactUrl,
            'sha256' => $sha256,
            'min_hw' => $minHw,
            'prerelease' => $picked['prerelease'],
            'manifest_url' => $manifestUrl,
            'github_authenticated' => $hasToken,
            'github_status' => $fetched['status'],
            'cached' => false,
        ];
        self::writeCache($deviceType, $payload);
        return $payload;
    }

    /**
     * Compare semver-ish strings. Returns 1 if $a > $b, -1 if $a < $b, 0 if equal/unknown.
     */
    public static function compareVersions(string $a, string $b): int
    {
        $na = self::normalizeVersion($a);
        $nb = self::normalizeVersion($b);
        if ($na === '' || $nb === '') {
            return 0;
        }
        return version_compare($na, $nb);
    }

    public static function normalizeVersion(string $version): string
    {
        $v = trim($version);
        $v = ltrim($v, 'vV');
        // Strip build metadata; keep prerelease suffix for version_compare.
        if (str_contains($v, '+')) {
            $v = explode('+', $v, 2)[0];
        }
        return $v;
    }

    public static function githubToken(): ?string
    {
        $token = trim((string) Config::get('firmware.github_token', ''));
        if ($token === '') {
            $env = getenv('LYNX_FIRMWARE_GITHUB_TOKEN');
            $token = is_string($env) ? trim($env) : '';
        }
        return $token !== '' ? $token : null;
    }

    /**
     * @param list<mixed> $list
     * @return array{tag: string, version: string, bin_url: string, manifest_url: ?string, prerelease: bool}|null
     */
    private static function pickLatestRelease(array $list, string $binPrefix, bool $allowPrerelease): ?array
    {
        $stable = null;
        $any = null;
        foreach ($list as $row) {
            if (!is_array($row) || !empty($row['draft'])) {
                continue;
            }
            $tag = isset($row['tag_name']) ? trim((string) $row['tag_name']) : '';
            if ($tag === '') {
                continue;
            }
            $assets = is_array($row['assets'] ?? null) ? $row['assets'] : [];
            $binUrl = null;
            $manifestUrl = null;
            foreach ($assets as $asset) {
                if (!is_array($asset)) {
                    continue;
                }
                $name = (string) ($asset['name'] ?? '');
                $browserUrl = (string) ($asset['browser_download_url'] ?? '');
                if ($name === '' || $browserUrl === '') {
                    continue;
                }
                if (
                    str_ends_with(strtolower($name), '.bin')
                    && str_starts_with($name, $binPrefix)
                    && !str_contains(strtolower($name), '.factory.')
                    && !str_contains(strtolower($name), 'bootloader')
                    && !str_contains(strtolower($name), 'partition')
                ) {
                    $binUrl = $browserUrl;
                }
                if (strcasecmp($name, 'manifest.json') === 0) {
                    $manifestUrl = $browserUrl;
                }
            }
            if ($binUrl === null) {
                continue;
            }
            $entry = [
                'tag' => $tag,
                'version' => ltrim($tag, 'vV'),
                'bin_url' => $binUrl,
                'manifest_url' => $manifestUrl,
                'prerelease' => !empty($row['prerelease']),
            ];
            $any ??= $entry;
            if (!$entry['prerelease']) {
                $stable ??= $entry;
                break; // GitHub returns newest first.
            }
            if ($allowPrerelease) {
                break;
            }
        }
        // Prefer stable; fall back to newest prerelease (matches Admin OTA picker).
        return $stable ?? $any;
    }

    /** @return array<string, mixed>|null */
    private static function fetchManifest(string $url): ?array
    {
        if (!preg_match(self::HTTPS_RE, $url)) {
            return null;
        }
        $res = self::httpGetRaw($url, false);
        if ($res['body'] === null) {
            return null;
        }
        $decoded = json_decode($res['body'], true);
        return is_array($decoded) ? $decoded : null;
    }

    /** @return array{list: list<mixed>|null, status: int|null} */
    private static function httpGetJsonList(string $url): array
    {
        $res = self::httpGetRaw($url, true);
        if ($res['body'] === null) {
            return ['list' => null, 'status' => $res['status']];
        }
        $arr = json_decode($res['body'], true);
        if (!is_array($arr) || !array_is_list($arr)) {
            return ['list' => null, 'status' => $res['status']];
        }
        return ['list' => $arr, 'status' => $res['status']];
    }

    /** @return array{body: ?string, status: ?int} */
    private static function httpGetRaw(string $url, bool $githubApi): array
    {
        $headers = $githubApi
            ? [
                'Accept: application/vnd.github+json',
                'User-Agent: LynxDevices-AceHost/1.0',
                'X-GitHub-Api-Version: 2022-11-28',
            ]
            : [
                'Accept: application/json',
                'User-Agent: LynxDevices-AceHost/1.0',
            ];
        $token = self::githubToken();
        if ($token !== null) {
            $headers[] = 'Authorization: Bearer ' . $token;
        }

        if (!function_exists('curl_init')) {
            $ctx = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    'timeout' => 20,
                    'header' => implode("\r\n", $headers) . "\r\n",
                    'ignore_errors' => true,
                ],
                'ssl' => [
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                ],
            ]);
            $raw = @file_get_contents($url, false, $ctx);
            $status = null;
            if (isset($http_response_header) && is_array($http_response_header)) {
                foreach ($http_response_header as $line) {
                    if (preg_match('/^HTTP\/\S+\s+(\d+)/', $line, $m)) {
                        $status = (int) $m[1];
                    }
                }
            }
            if ($raw === false || $status === null || $status < 200 || $status >= 300) {
                return ['body' => null, 'status' => $status];
            }
            return ['body' => (string) $raw, 'status' => $status];
        }

        $ch = curl_init($url);
        if ($ch === false) {
            return ['body' => null, 'status' => null];
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($raw === false || $code < 200 || $code >= 300) {
            return ['body' => null, 'status' => $code > 0 ? $code : null];
        }
        return ['body' => (string) $raw, 'status' => $code];
    }

    /** @return array{fetched_at: int, payload: array<string, mixed>}|null */
    private static function readCache(string $deviceType): ?array
    {
        try {
            $pdo = Database::pdo();
            $stmt = $pdo->prepare('SELECT value_json FROM app_settings WHERE `key` = :key LIMIT 1');
            $stmt->execute([':key' => self::CACHE_KEY_PREFIX . $deviceType]);
            $raw = $stmt->fetchColumn();
        } catch (Throwable) {
            return null;
        }
        if ($raw === false || $raw === null) {
            return null;
        }
        $decoded = json_decode((string) $raw, true);
        if (!is_array($decoded) || !isset($decoded['fetched_at'], $decoded['payload']) || !is_array($decoded['payload'])) {
            return null;
        }
        return [
            'fetched_at' => (int) $decoded['fetched_at'],
            'payload' => $decoded['payload'],
        ];
    }

    /** @param array<string, mixed> $payload */
    private static function writeCache(string $deviceType, array $payload): void
    {
        try {
            $pdo = Database::pdo();
        } catch (Throwable) {
            return;
        }
        $now = self::nowMs();
        $encoded = json_encode(
            ['fetched_at' => $now, 'payload' => $payload],
            JSON_UNESCAPED_SLASHES
        );
        if ($encoded === false) {
            return;
        }
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO app_settings (`key`, value_json, updated_at, updated_by)
                 VALUES (:key, CAST(:value AS JSON), :updated_at, NULL)
                 ON DUPLICATE KEY UPDATE
                   value_json = VALUES(value_json),
                   updated_at = VALUES(updated_at)'
            );
            $stmt->execute([
                ':key' => self::CACHE_KEY_PREFIX . $deviceType,
                ':value' => $encoded,
                ':updated_at' => $now,
            ]);
        } catch (Throwable) {
            // Cache is best-effort on Ace Host.
        }
    }

    private static function nowMs(): int
    {
        return (int) round(microtime(true) * 1000);
    }
}
