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
    private const MAX_BYTES = 16_000_000;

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

        $picked = self::pickAppBinAsset($release, $binPrefix);
        if ($picked === null) {
            Response::error(
                'bin_not_found',
                sprintf('No %s*.bin app asset on this release (factory/multipart-only images are skipped here)', $binPrefix),
                404
            );
        }

        self::streamBinary($picked['url'], $picked['name']);
    }

    /**
     * GET /api/admin/firmware/releases/{tag}/flash-parts?device_type=
     * Returns the ESP32 multi-part flash map (from release flash_parts.json or synthesized).
     */
    public static function flashParts(): void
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

        $tag = self::requireTag();
        $owner = (string) $meta['github_owner'];
        $repo = (string) $meta['github_repo'];
        $binPrefix = (string) $meta['bin_prefix'];
        $flashDefaults = is_array($meta['flash_defaults'] ?? null)
            ? $meta['flash_defaults']
            : FirmwareReposStore::flashDefaultsForChip('ESP32-S3');
        $layout = (string) ($flashDefaults['flash_layout'] ?? 'single');

        if ($layout !== 'esp32-multipart') {
            Response::error(
                'not_multipart',
                'This device_type uses a single-image USB flash (ESP8266-style). Use /bin instead.',
                400
            );
        }

        $release = self::fetchRelease($owner, $repo, $tag);
        $assets = self::assetIndex($release);

        $partsDoc = null;
        if (isset($assets['flash_parts.json'])) {
            $partsDoc = self::httpGetJsonObject($assets['flash_parts.json']['url']);
        }

        $parts = [];
        if (is_array($partsDoc) && is_array($partsDoc['parts'] ?? null)) {
            foreach ($partsDoc['parts'] as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $name = trim((string) ($row['name'] ?? ''));
                $offset = trim((string) ($row['offset'] ?? ''));
                if ($name === '' || $offset === '') {
                    continue;
                }
                $parts[] = ['name' => $name, 'offset' => $offset];
            }
        }

        if ($parts === []) {
            $app = self::pickAppBinAsset($release, $binPrefix);
            if ($app === null) {
                Response::error(
                    'bin_not_found',
                    'ESP32 USB flash needs flash_parts.json (or app .bin + bootloader/partitions/boot_app0). '
                    . 'Publish a PoolMan release that includes those assets, or flash via PlatformIO.',
                    404
                );
            }
            $parts = [
                ['name' => 'bootloader.bin', 'offset' => '0x0'],
                ['name' => 'partitions.bin', 'offset' => '0x8000'],
                ['name' => 'boot_app0.bin', 'offset' => '0xe000'],
                ['name' => $app['name'], 'offset' => '0x10000'],
            ];
        }

        // Resolve __app__ placeholder to the real app asset name.
        foreach ($parts as &$part) {
            if (($part['name'] ?? '') === '__app__') {
                $app = self::pickAppBinAsset($release, $binPrefix);
                if ($app === null) {
                    Response::error('bin_not_found', 'App .bin missing on this release', 404);
                }
                $part['name'] = $app['name'];
            }
        }
        unset($part);

        $missing = [];
        $resolved = [];
        foreach ($parts as $part) {
            $name = (string) $part['name'];
            if (!isset($assets[$name])) {
                $missing[] = $name;
                continue;
            }
            $resolved[] = [
                'name' => $name,
                'offset' => (string) $part['offset'],
                'size' => $assets[$name]['size'],
                'proxy_url' => '/lynxdevices/api/admin/firmware/releases/'
                    . rawurlencode($tag)
                    . '/asset?device_type='
                    . rawurlencode($deviceType)
                    . '&name='
                    . rawurlencode($name),
            ];
        }

        if ($missing !== []) {
            Response::error(
                'flash_parts_incomplete',
                'Release is missing USB flash assets: ' . implode(', ', $missing)
                    . '. Need bootloader.bin, partitions.bin, boot_app0.bin, and the app .bin '
                    . '(see flash_parts.json). Do not flash the app .bin alone at 0x0.',
                404
            );
        }

        // Prefer keep so clients never rewrite bootloader headers; release flash_parts.json
        // historically advertised qio even though built images use DIO in the ESP image header.
        $mode = (string) ($flashDefaults['flash_mode'] ?? 'keep');
        $freq = (string) ($flashDefaults['flash_freq'] ?? 'keep');
        $size = (string) ($flashDefaults['flash_size'] ?? 'keep');
        if ($mode === '' || strcasecmp($mode, 'qio') === 0) {
            $mode = 'keep';
        }
        if ($freq === '') {
            $freq = 'keep';
        }
        if ($size === '') {
            $size = 'keep';
        }

        Response::json([
            'ok' => true,
            'device_type' => $deviceType,
            'tag' => $tag,
            'chip' => (string) ($partsDoc['chip'] ?? $flashDefaults['chip'] ?? 'ESP32-S3'),
            'flash_mode' => $mode,
            'flash_freq' => $freq,
            'flash_size' => $size,
            'baudrate' => (int) ($partsDoc['baudrate'] ?? $flashDefaults['baudrate'] ?? 115200),
            'flash_layout' => 'esp32-multipart',
            'parts' => $resolved,
            'source' => isset($assets['flash_parts.json']) ? 'release' : 'synthesized',
            'note' =>
                'flash_mode/freq/size are keep — do not patch prebuilt bootloader headers '
                . '(PoolMan release bins are DIO in the image header).',
        ]);
    }

    /**
     * GET /api/admin/firmware/releases/{tag}/asset?device_type=&name=
     * Proxy a named Release asset (bootloader.bin, partitions.bin, app .bin, …).
     */
    public static function downloadAsset(): void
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

        $tag = self::requireTag();
        $name = isset($_GET['name']) ? trim((string) $_GET['name']) : '';
        if ($name === '' || !preg_match('/^[A-Za-z0-9._+-]{1,128}$/', $name)) {
            Response::error('invalid_name', 'Asset name is required', 400);
        }
        // Path traversal / unexpected types.
        if (str_contains($name, '/') || str_contains($name, '\\') || str_contains($name, '..')) {
            Response::error('invalid_name', 'Asset name is invalid', 400);
        }

        $owner = (string) $meta['github_owner'];
        $repo = (string) $meta['github_repo'];
        $release = self::fetchRelease($owner, $repo, $tag);
        $assets = self::assetIndex($release);
        if (!isset($assets[$name])) {
            Response::error('asset_not_found', 'Asset not found on this release: ' . $name, 404);
        }

        self::streamBinary($assets[$name]['url'], $name);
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
            $hasFlashParts = false;
            $hasBootloader = false;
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
                if (strcasecmp($name, 'flash_parts.json') === 0) {
                    $hasFlashParts = true;
                }
                if (strcasecmp($name, 'bootloader.bin') === 0) {
                    $hasBootloader = true;
                }
                if (
                    str_ends_with(strtolower($name), '.bin')
                    && str_starts_with($name, $binPrefix)
                    && !str_contains(strtolower($name), '.factory.')
                ) {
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
                'usb_flash' => ($hasFlashParts || $hasBootloader) ? 'multipart' : 'single',
                'has_flash_parts' => $hasFlashParts || $hasBootloader,
                'proxy_bin_url' => '/lynxdevices/api/admin/firmware/releases/'
                    . rawurlencode($tag) . '/bin?device_type=' . rawurlencode($deviceType),
                'proxy_flash_parts_url' => '/lynxdevices/api/admin/firmware/releases/'
                    . rawurlencode($tag) . '/flash-parts?device_type=' . rawurlencode($deviceType),
            ];
        }
        return $releases;
    }

    /** @return array{name: string, url: string, size: int|null}|null */
    private static function pickAppBinAsset(array $release, string $binPrefix): ?array
    {
        $assets = is_array($release['assets'] ?? null) ? $release['assets'] : [];
        $fallback = null;
        foreach ($assets as $asset) {
            if (!is_array($asset)) {
                continue;
            }
            $name = (string) ($asset['name'] ?? '');
            $browserUrl = (string) ($asset['browser_download_url'] ?? '');
            if ($name === '' || $browserUrl === '') {
                continue;
            }
            if (!str_ends_with(strtolower($name), '.bin') || !str_starts_with($name, $binPrefix)) {
                continue;
            }
            if (str_contains(strtolower($name), '.factory.')) {
                continue;
            }
            $row = [
                'name' => $name,
                'url' => $browserUrl,
                'size' => isset($asset['size']) ? (int) $asset['size'] : null,
            ];
            // Prefer exact app image over other prefixed bins.
            if (!str_contains($name, 'bootloader') && !str_contains($name, 'partition')) {
                return $row;
            }
            $fallback ??= $row;
        }
        return $fallback;
    }

    private static function requireTag(): string
    {
        $tag = Request::routeParam('tag');
        if ($tag === null || trim($tag) === '') {
            Response::error('invalid_tag', 'Release tag is required', 400);
        }
        $tag = trim($tag);
        if (!preg_match('/^[A-Za-z0-9._-]{1,64}$/', $tag)) {
            Response::error('invalid_tag', 'Release tag format is invalid', 400);
        }
        return $tag;
    }

    /** @return array<string, mixed> */
    private static function fetchRelease(string $owner, string $repo, string $tag): array
    {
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
        return $release;
    }

    /**
     * @param array<string, mixed> $release
     * @return array<string, array{name: string, url: string, size: int|null}>
     */
    private static function assetIndex(array $release): array
    {
        $out = [];
        $assets = is_array($release['assets'] ?? null) ? $release['assets'] : [];
        foreach ($assets as $asset) {
            if (!is_array($asset)) {
                continue;
            }
            $name = (string) ($asset['name'] ?? '');
            $browserUrl = (string) ($asset['browser_download_url'] ?? '');
            if ($name === '' || $browserUrl === '') {
                continue;
            }
            $out[$name] = [
                'name' => $name,
                'url' => $browserUrl,
                'size' => isset($asset['size']) ? (int) $asset['size'] : null,
            ];
        }
        return $out;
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
