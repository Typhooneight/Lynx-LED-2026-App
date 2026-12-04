<?php
declare(strict_types=1);

namespace Lynx\Controllers;

use Lynx\Auth\AuthService;
use Lynx\Config;
use Lynx\Request;
use Lynx\Response;

/**
 * Staff helpers for USB Web Serial flashing: list GitHub Release .bin assets
 * and proxy download (avoids browser CORS on githubusercontent).
 */
final class AdminFirmwareController
{
    private const DEFAULT_OWNER = 'Typhooneight';
    private const DEFAULT_REPO = 'Lynx-LED-2026-Firmware';
    private const BIN_PREFIX = 'lynx-led-esp8266-';
    private const MAX_BYTES = 4_000_000;

    /** GET /api/admin/firmware/releases — published releases with .bin (+ optional manifest). */
    public static function listReleases(): void
    {
        AuthService::requireUser(['administrator', 'operator']);
        [$owner, $repo] = self::repo();
        $hasToken = self::githubToken() !== null;

        $url = sprintf(
            'https://api.github.com/repos/%s/%s/releases?per_page=20',
            rawurlencode($owner),
            rawurlencode($repo)
        );
        $fetched = self::httpGetJsonList($url);
        // Soft-degrade: private repo / no releases / outbound failure must not block local .bin flash.
        if ($fetched['list'] === null) {
            $hint = $hasToken
                ? 'GitHub API request failed (check token scopes / network). Use a local .bin until releases are reachable.'
                : 'Firmware repo looks private or unreachable without a server-held token. '
                    . 'Set firmware.github_token in config.local.php (contents:read), or flash a local .bin.';
            Response::json([
                'repo' => $owner . '/' . $repo,
                'flash_defaults' => self::flashDefaults(),
                'releases' => [],
                'github_authenticated' => $hasToken,
                'warning' => $hint,
                'github_status' => $fetched['status'],
            ]);
        }

        $releases = [];
        foreach ($fetched['list'] as $row) {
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
                if (str_ends_with(strtolower($name), '.bin') && str_starts_with($name, self::BIN_PREFIX)) {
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
                    . rawurlencode($tag) . '/bin',
            ];
        }

        $out = [
            'repo' => $owner . '/' . $repo,
            'flash_defaults' => self::flashDefaults(),
            'releases' => $releases,
            'github_authenticated' => $hasToken,
        ];
        if ($releases === []) {
            $out['warning'] = 'No GitHub Release assets matching lynx-led-esp8266-*.bin yet. '
                . 'Publish a release, or flash a local PlatformIO .bin.';
        }
        Response::json($out);
    }

    /**
     * GET /api/admin/firmware/releases/{tag}/bin
     * Streams the Release .bin for the given tag (staff session required).
     */
    public static function downloadBin(): void
    {
        AuthService::requireUser(['administrator', 'operator']);
        [$owner, $repo] = self::repo();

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
                && str_starts_with($name, self::BIN_PREFIX)
            ) {
                $binUrl = $browserUrl;
                $binName = $name;
                break;
            }
        }
        if ($binUrl === null) {
            Response::error('bin_not_found', 'No lynx-led-esp8266-*.bin asset on this release', 404);
        }

        self::streamBinary($binUrl, $binName ?? (self::BIN_PREFIX . $tag . '.bin'));
    }

    /** @return array{0: string, 1: string} */
    private static function repo(): array
    {
        $owner = (string) Config::get('firmware.github_owner', self::DEFAULT_OWNER);
        $repo = (string) Config::get('firmware.github_repo', self::DEFAULT_REPO);
        if ($owner === '') {
            $owner = self::DEFAULT_OWNER;
        }
        if ($repo === '') {
            $repo = self::DEFAULT_REPO;
        }
        return [$owner, $repo];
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

    /** @return array<string, mixed> */
    private static function flashDefaults(): array
    {
        return [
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
        ];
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
