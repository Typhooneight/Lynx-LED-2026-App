<?php
declare(strict_types=1);

namespace Lynx\Controllers;

use Lynx\Activity;
use Lynx\Auth\AuthService;
use Lynx\Config;
use Lynx\FirmwareReposStore;
use Lynx\Request;
use Lynx\Response;
use InvalidArgumentException;

/**
 * Staff helpers for USB Web Serial flashing: list GitHub Release .bin assets
 * per device_type and proxy download (avoids browser CORS on githubusercontent).
 * Repository list is editable (add/remove) and stored in app_settings.
 */
final class AdminFirmwareController
{
    private const MAX_BYTES = 8_000_000;

    /** GET /api/admin/firmware/releases — repositories + releases (optional ?device_type=). */
    public static function listReleases(): void
    {
        AuthService::requireUser(['administrator', 'operator']);
        $hasToken = self::githubToken() !== null;
        $catalog = FirmwareReposStore::list();
        $requested = self::requestedDeviceType($catalog);

        $repositories = [];
        foreach ($catalog as $meta) {
            $deviceType = (string) ($meta['device_type'] ?? '');
            if ($deviceType === '') {
                continue;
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

            $warning = null;
            $releases = [];
            if ($fetched['list'] === null) {
                $warning = $hasToken
                    ? 'GitHub API request failed (check token scopes / network). Use a local .bin until releases are reachable.'
                    : 'Firmware repo looks private or unreachable without a server-held token. '
                        . 'Set firmware.github_token in config.local.php (contents:read), or flash a local .bin.';
            } else {
                $releases = self::mapReleases(
                    $fetched['list'],
                    $deviceType,
                    $binPrefix
                );
                if ($releases === []) {
                    $warning = sprintf(
                        'No GitHub Release assets matching %s*.bin yet. Publish a release, or flash a local PlatformIO .bin.',
                        $binPrefix
                    );
                }
            }

            $repositories[] = [
                'device_type' => $deviceType,
                'label' => (string) ($meta['label'] ?? $deviceType),
                'owner' => $owner,
                'repo' => $repo,
                'full_name' => $owner . '/' . $repo,
                'html_url' => 'https://github.com/' . rawurlencode($owner) . '/' . rawurlencode($repo),
                'bin_prefix' => $binPrefix,
                'hw_revision' => (string) ($meta['hw_revision'] ?? ''),
                'flash_defaults' => is_array($meta['flash_defaults'] ?? null)
                    ? $meta['flash_defaults']
                    : FirmwareReposStore::flashDefaultsForChip('ESP8266'),
                'builtin' => !empty($meta['builtin']),
                'releases' => $releases,
                'warning' => $warning,
                'github_status' => $fetched['status'],
            ];
        }

        $selected = null;
        foreach ($repositories as $row) {
            if ($row['device_type'] === $requested) {
                $selected = $row;
                break;
            }
        }
        if ($selected === null && $repositories !== []) {
            $selected = $repositories[0];
        }

        Response::json([
            'device_type' => $selected['device_type'] ?? $requested,
            'repositories' => $repositories,
            // Backward-compatible flat fields for the selected / default device_type.
            'repo' => $selected['full_name'] ?? '',
            'flash_defaults' => $selected['flash_defaults'] ?? null,
            'releases' => $selected['releases'] ?? [],
            'warning' => $selected['warning'] ?? null,
            'github_authenticated' => $hasToken,
            'github_status' => $selected['github_status'] ?? null,
        ]);
    }

    /**
     * POST /api/admin/firmware/repositories
     * Body: device_type, label?, github_owner|owner, github_repo|repo|full_name,
     *       bin_prefix, hw_revision?, chip? (ESP8266|ESP32-S3)
     */
    public static function addRepository(): void
    {
        $auth = AuthService::requireUser(['administrator', 'operator']);
        $body = Request::jsonBody();
        try {
            $result = FirmwareReposStore::add($body, $auth['user']['id'] ?? null);
        } catch (InvalidArgumentException $e) {
            Response::error('invalid_repository', $e->getMessage(), 400);
        }

        Activity::log('firmware.repository_added', $auth['user']['id'] ?? null, null, [
            'device_type' => $result['item']['device_type'],
            'full_name' => $result['item']['github_owner'] . '/' . $result['item']['github_repo'],
        ]);

        Response::json([
            'ok' => true,
            'repository' => self::publicRepoRow($result['item']),
            'repositories' => array_map([self::class, 'publicRepoRow'], $result['items']),
        ], 201);
    }

    /** DELETE /api/admin/firmware/repositories/{device_type} */
    public static function removeRepository(): void
    {
        $auth = AuthService::requireUser(['administrator', 'operator']);
        $deviceType = Request::routeParam('device_type');
        if ($deviceType === null || trim($deviceType) === '') {
            Response::error('invalid_device_type', 'device_type is required', 400);
        }
        try {
            $result = FirmwareReposStore::remove(trim($deviceType), $auth['user']['id'] ?? null);
        } catch (InvalidArgumentException $e) {
            Response::error('not_found', $e->getMessage(), 404);
        }

        Activity::log('firmware.repository_removed', $auth['user']['id'] ?? null, null, [
            'device_type' => $result['removed']['device_type'],
            'full_name' => $result['removed']['github_owner'] . '/' . $result['removed']['github_repo'],
        ]);

        Response::json([
            'ok' => true,
            'removed' => self::publicRepoRow($result['removed']),
            'repositories' => array_map([self::class, 'publicRepoRow'], $result['items']),
        ]);
    }

    /** POST /api/admin/firmware/repositories/reset — restore built-in LED + PoolMan entries. */
    public static function resetRepositories(): void
    {
        $auth = AuthService::requireUser(['administrator', 'operator']);
        $items = FirmwareReposStore::resetToDefaults($auth['user']['id'] ?? null);
        Activity::log('firmware.repositories_reset', $auth['user']['id'] ?? null, null, [
            'count' => count($items),
        ]);
        Response::json([
            'ok' => true,
            'repositories' => array_map([self::class, 'publicRepoRow'], $items),
        ]);
    }

    /**
     * GET /api/admin/firmware/releases/{tag}/bin?device_type=
     * Streams the Release .bin for the given tag (staff session required).
     */
    public static function downloadBin(): void
    {
        AuthService::requireUser(['administrator', 'operator']);
        $catalog = FirmwareReposStore::list();
        $deviceType = self::requestedDeviceType($catalog);
        $meta = FirmwareReposStore::get($deviceType);
        if ($meta === null) {
            Response::error(
                'invalid_device_type',
                'device_type must be one of the configured firmware repositories',
                400
            );
        }

        $owner = (string) $meta['github_owner'];
        $repo = (string) $meta['github_repo'];
        $binPrefix = (string) $meta['bin_prefix'];

        $tag = Request::routeParam('tag');
        if ($tag === null || trim($tag) === '') {
            Response::error('invalid_tag', 'Release tag is required', 400);
        }
        $tag = trim($tag);
        if (!preg_match('/^[A-Za-z0-9._-]{1,64}$/', $tag)) {
            Response::error('invalid_tag', 'Release tag format is invalid', 400);
        }

        $url = sprintf(
            'https://api.github.com/repos/%s/%s/releases/tags/%s',
            rawurlencode($owner),
            rawurlencode($repo),
            rawurlencode($tag)
        );
        $release = self::httpGetJsonObject($url);
        if ($release === null) {
            Response::error('release_not_found', 'GitHub Release not found for tag', 404);
        }

        $binUrl = null;
        $binName = null;
        $assets = is_array($release['assets'] ?? null) ? $release['assets'] : [];
        foreach ($assets as $asset) {
            if (!is_array($asset)) {
                continue;
            }
            $name = (string) ($asset['name'] ?? '');
            $browserUrl = (string) ($asset['browser_download_url'] ?? '');
            if (
                $name !== ''
                && $browserUrl !== ''
                && str_ends_with(strtolower($name), '.bin')
                && str_starts_with($name, $binPrefix)
            ) {
                $binUrl = $browserUrl;
                $binName = $name;
                break;
            }
        }
        if ($binUrl === null) {
            Response::error(
                'bin_not_found',
                sprintf('No %s*.bin asset on this release', $binPrefix),
                404
            );
        }

        self::streamBinary($binUrl, $binName ?? ($binPrefix . $tag . '.bin'));
    }

    /**
     * @param list<array<string, mixed>> $catalog
     */
    private static function requestedDeviceType(array $catalog): string
    {
        $types = [];
        foreach ($catalog as $row) {
            $t = (string) ($row['device_type'] ?? '');
            if ($t !== '') {
                $types[] = $t;
            }
        }
        $raw = isset($_GET['device_type']) ? strtolower(trim((string) $_GET['device_type'])) : '';
        if ($raw === '') {
            return $types[0] ?? 'lynx_led';
        }
        if ($types !== [] && !in_array($raw, $types, true)) {
            Response::error(
                'invalid_device_type',
                'device_type must be one of: ' . implode(', ', $types),
                400
            );
        }
        return $raw;
    }

    /**
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private static function publicRepoRow(array $meta): array
    {
        $owner = (string) ($meta['github_owner'] ?? '');
        $repo = (string) ($meta['github_repo'] ?? '');
        return [
            'device_type' => (string) ($meta['device_type'] ?? ''),
            'label' => (string) ($meta['label'] ?? ''),
            'owner' => $owner,
            'repo' => $repo,
            'full_name' => $owner . '/' . $repo,
            'html_url' => 'https://github.com/' . rawurlencode($owner) . '/' . rawurlencode($repo),
            'bin_prefix' => (string) ($meta['bin_prefix'] ?? ''),
            'hw_revision' => (string) ($meta['hw_revision'] ?? ''),
            'flash_defaults' => is_array($meta['flash_defaults'] ?? null)
                ? $meta['flash_defaults']
                : FirmwareReposStore::flashDefaultsForChip('ESP8266'),
            'builtin' => !empty($meta['builtin']),
        ];
    }

    /**
     * @param list<mixed> $list
     * @return list<array<string, mixed>>
     */
    private static function mapReleases(array $list, string $deviceType, string $binPrefix): array
    {
        $releases = [];
        foreach ($list as $row) {
            if (!is_array($row)) {
                continue;
            }
            if (!empty($row['draft'])) {
                continue;
            }
            $tag = isset($row['tag_name']) ? trim((string) $row['tag_name']) : '';
            if ($tag === '') {
                continue;
            }
            $assets = is_array($row['assets'] ?? null) ? $row['assets'] : [];
            $bin = null;
            $manifest = null;
            foreach ($assets as $asset) {
                if (!is_array($asset)) {
                    continue;
                }
                $name = (string) ($asset['name'] ?? '');
                $browserUrl = (string) ($asset['browser_download_url'] ?? '');
                $size = isset($asset['size']) ? (int) $asset['size'] : null;
                if ($name === '' || $browserUrl === '') {
                    continue;
                }
                if (str_ends_with(strtolower($name), '.bin') && str_starts_with($name, $binPrefix)) {
                    $bin = [
                        'name' => $name,
                        'url' => $browserUrl,
                        'size' => $size,
                    ];
                }
                if (strcasecmp($name, 'manifest.json') === 0) {
                    $manifest = [
                        'name' => $name,
                        'url' => $browserUrl,
                        'size' => $size,
                    ];
                }
            }
            if ($bin === null) {
                continue;
            }
            $releases[] = [
                'tag' => $tag,
                'name' => (string) ($row['name'] ?? $tag),
                'prerelease' => !empty($row['prerelease']),
                'published_at' => $row['published_at'] ?? null,
                'bin' => $bin,
                'manifest' => $manifest,
                'proxy_bin_url' => '/lynx_led/api/admin/firmware/releases/'
                    . rawurlencode($tag) . '/bin?device_type=' . rawurlencode($deviceType),
            ];
        }
        return $releases;
    }

    private static function githubToken(): ?string
    {
        $token = trim((string) Config::get('firmware.github_token', ''));
        if ($token === '') {
            $env = getenv('LYNX_FIRMWARE_GITHUB_TOKEN');
            $token = is_string($env) ? trim($env) : '';
        }
        return $token !== '' ? $token : null;
    }

    /** @return list<string> */
    private static function githubHeaders(bool $forBinary = false): array
    {
        $headers = [
            $forBinary ? 'Accept: application/octet-stream' : 'Accept: application/vnd.github+json',
            'User-Agent: LynxLED-AceHost/1.0',
            'X-GitHub-Api-Version: 2022-11-28',
        ];
        $token = self::githubToken();
        if ($token !== null) {
            $headers[] = 'Authorization: Bearer ' . $token;
        }
        return $headers;
    }

    /**
     * @return array{list: list<mixed>|null, status: int|null}
     */
    private static function httpGetJsonList(string $url): array
    {
        $res = self::httpGetRaw($url);
        if ($res['body'] === null) {
            return ['list' => null, 'status' => $res['status']];
        }
        $arr = json_decode($res['body'], true);
        if (!is_array($arr) || !array_is_list($arr)) {
            return ['list' => null, 'status' => $res['status']];
        }
        return ['list' => $arr, 'status' => $res['status']];
    }

    /** @return array<string, mixed>|null */
    private static function httpGetJsonObject(string $url): ?array
    {
        $res = self::httpGetRaw($url);
        if ($res['body'] === null) {
            return null;
        }
        $decoded = json_decode($res['body'], true);
        if (!is_array($decoded) || array_is_list($decoded)) {
            return null;
        }
        return $decoded;
    }

    /** @return array{body: ?string, status: ?int} */
    private static function httpGetRaw(string $url): array
    {
        $headers = self::githubHeaders(false);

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

    private static function streamBinary(string $url, string $filename): never
    {
        if (!function_exists('curl_init')) {
            Response::error('curl_required', 'Server cannot stream firmware without curl', 500);
        }

        $ch = curl_init($url);
        if ($ch === false) {
            Response::error('download_failed', 'Could not start firmware download', 502);
        }

        $bytes = 0;
        $started = false;
        $fail = false;

        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => self::githubHeaders(true),
            CURLOPT_HEADERFUNCTION => static function ($ch, string $header) use (&$started, $filename): int {
                return strlen($header);
            },
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$bytes, &$started, &$fail, $filename): int {
                if ($fail) {
                    return 0;
                }
                $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                if ($code > 0 && ($code < 200 || $code >= 300)) {
                    $fail = true;
                    return 0;
                }
                if (!$started) {
                    $started = true;
                    http_response_code(200);
                    header('Content-Type: application/octet-stream');
                    header('Content-Disposition: attachment; filename="' . str_replace('"', '', $filename) . '"');
                    header('Cache-Control: no-store');
                    header('X-Content-Type-Options: nosniff');
                }
                $bytes += strlen($chunk);
                if ($bytes > self::MAX_BYTES) {
                    $fail = true;
                    return 0;
                }
                echo $chunk;
                return strlen($chunk);
            },
        ]);

        $ok = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($ok === false || $fail || $code < 200 || $code >= 300 || $bytes === 0) {
            if (!$started) {
                Response::error('download_failed', 'Firmware download from GitHub failed', 502);
            }
            exit;
        }
        exit;
    }
}
