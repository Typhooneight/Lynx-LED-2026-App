<?php
declare(strict_types=1);

namespace Lynx\Controllers;

use Lynx\Auth\AuthService;
use Lynx\Config;
use Lynx\Request;
use Lynx\Response;
use Lynx\SchemaPatch;

/**
 * Staff helpers for USB Web Serial flashing: list GitHub Release .bin assets
 * per device_type and proxy download (avoids browser CORS on githubusercontent).
 */
final class AdminFirmwareController
{
    private const DEFAULT_OWNER = 'Typhooneight';
    private const MAX_BYTES = 8_000_000;

    /**
     * Built-in firmware source catalog (repo + asset prefix + flash defaults).
     * Config may override owner/repo per device_type under firmware.repos.{type}.
     *
     * @return array<string, array{
     *   label: string,
     *   github_owner: string,
     *   github_repo: string,
     *   bin_prefix: string,
     *   hw_revision: string,
     *   flash_defaults: array<string, mixed>
     * }>
     */
    private static function productCatalog(): array
    {
        return [
            'lynx_led' => [
                'label' => 'Lynx LED',
                'github_owner' => self::DEFAULT_OWNER,
                'github_repo' => 'Lynx-LED-2026-Firmware',
                'bin_prefix' => 'lynx-led-esp8266-',
                'hw_revision' => 'esp8266-pwm-v1',
                'flash_defaults' => [
                    'chip' => 'ESP8266',
                    'board' => 'nodemcuv2',
                    'flash_mode' => 'dio',
                    'flash_freq' => '40m',
                    'flash_size' => '4MB',
                    'flash_offset' => '0x0',
                    'baudrate' => 115200,
                    'upload_baudrate' => 921600,
                    'boot_note' =>
                        'Most NodeMCU boards auto-enter bootloader via DTR/RTS. '
                        . 'If connect fails, hold FLASH (GPIO0) and tap RESET, then retry.',
                ],
            ],
            'lynx_poolman' => [
                'label' => 'Lynx PoolMan',
                'github_owner' => self::DEFAULT_OWNER,
                'github_repo' => 'Lynx-PoolMan-2026-Firmware',
                'bin_prefix' => 'lynx-poolman-esp32s3-',
                'hw_revision' => 'esp32s3-poolman-v1',
                'flash_defaults' => [
                    'chip' => 'ESP32-S3',
                    'board' => 'esp32-s3-devkitc-1',
                    'flash_mode' => 'qio',
                    'flash_freq' => '80m',
                    'flash_size' => '16MB',
                    'flash_offset' => '0x0',
                    'baudrate' => 115200,
                    'upload_baudrate' => 921600,
                    'boot_note' =>
                        'ESP32-S3 USB-CDC boards usually auto-reset into the bootloader. '
                        . 'If connect stalls, hold BOOT and tap RESET, then retry.',
                ],
            ],
        ];
    }

    /** GET /api/admin/firmware/releases — repositories + releases (optional ?device_type=). */
    public static function listReleases(): void
    {
        AuthService::requireUser(['administrator', 'operator']);
        $hasToken = self::githubToken() !== null;
        $requested = self::requestedDeviceType();

        $repositories = [];
        foreach (SchemaPatch::knownDeviceTypes() as $deviceType) {
            $meta = self::resolveProduct($deviceType);
            if ($meta === null) {
                continue;
            }
            $owner = $meta['github_owner'];
            $repo = $meta['github_repo'];
            $binPrefix = $meta['bin_prefix'];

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
                'label' => $meta['label'],
                'owner' => $owner,
                'repo' => $repo,
                'full_name' => $owner . '/' . $repo,
                'html_url' => 'https://github.com/' . rawurlencode($owner) . '/' . rawurlencode($repo),
                'bin_prefix' => $binPrefix,
                'hw_revision' => $meta['hw_revision'],
                'flash_defaults' => $meta['flash_defaults'],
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
     * GET /api/admin/firmware/releases/{tag}/bin?device_type=
     * Streams the Release .bin for the given tag (staff session required).
     */
    public static function downloadBin(): void
    {
        AuthService::requireUser(['administrator', 'operator']);
        $deviceType = self::requestedDeviceType();
        $meta = self::resolveProduct($deviceType);
        if ($meta === null) {
            Response::error(
                'invalid_device_type',
                'device_type must be one of: ' . implode(', ', SchemaPatch::knownDeviceTypes()),
                400
            );
        }

        $owner = $meta['github_owner'];
        $repo = $meta['github_repo'];
        $binPrefix = $meta['bin_prefix'];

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

    private static function requestedDeviceType(): string
    {
        $raw = isset($_GET['device_type']) ? strtolower(trim((string) $_GET['device_type'])) : '';
        if ($raw === '') {
            return 'lynx_led';
        }
        if (!in_array($raw, SchemaPatch::knownDeviceTypes(), true)) {
            Response::error(
                'invalid_device_type',
                'device_type must be one of: ' . implode(', ', SchemaPatch::knownDeviceTypes()),
                400
            );
        }
        return $raw;
    }

    /**
     * @return array{
     *   label: string,
     *   github_owner: string,
     *   github_repo: string,
     *   bin_prefix: string,
     *   hw_revision: string,
     *   flash_defaults: array<string, mixed>
     * }|null
     */
    private static function resolveProduct(string $deviceType): ?array
    {
        $catalog = self::productCatalog();
        if (!isset($catalog[$deviceType])) {
            return null;
        }
        $base = $catalog[$deviceType];

        $globalOwner = trim((string) Config::get('firmware.github_owner', self::DEFAULT_OWNER));
        if ($globalOwner === '') {
            $globalOwner = self::DEFAULT_OWNER;
        }

        // Legacy single-repo keys still apply to lynx_led so existing config.local.php keeps working.
        if ($deviceType === 'lynx_led') {
            $legacyRepo = trim((string) Config::get('firmware.github_repo', $base['github_repo']));
            if ($legacyRepo !== '') {
                $base['github_repo'] = $legacyRepo;
            }
            $base['github_owner'] = $globalOwner;
        } else {
            $base['github_owner'] = $globalOwner;
        }

        $override = Config::get('firmware.repos.' . $deviceType, null);
        if (is_array($override)) {
            foreach (['github_owner', 'github_repo', 'bin_prefix', 'hw_revision', 'label'] as $key) {
                if (isset($override[$key]) && is_string($override[$key]) && trim($override[$key]) !== '') {
                    $base[$key] = trim($override[$key]);
                }
            }
            if (isset($override['flash_defaults']) && is_array($override['flash_defaults'])) {
                $base['flash_defaults'] = array_replace(
                    $base['flash_defaults'],
                    $override['flash_defaults']
                );
            }
        }

        return $base;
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
