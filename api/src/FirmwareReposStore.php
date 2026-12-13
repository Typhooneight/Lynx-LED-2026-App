<?php
declare(strict_types=1);

namespace Lynx;

use PDO;
use PDOException;
use Throwable;

/**
 * Persisted firmware GitHub repo catalog (USB flash + future per-type OTA).
 * Stored in app_settings key firmware.repositories; seeds from built-ins on first write.
 */
final class FirmwareReposStore
{
    public const SETTINGS_KEY = 'firmware.repositories';
    private const DEFAULT_OWNER = 'Typhooneight';

    /**
     * Built-in catalog keyed by device_type.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function builtinCatalog(): array
    {
        return [
            'lynx_led' => [
                'device_type' => 'lynx_led',
                'label' => 'Lynx LED',
                'github_owner' => self::DEFAULT_OWNER,
                'github_repo' => 'Lynx-LED-2026-Firmware',
                'bin_prefix' => 'lynx-led-esp8266-',
                'hw_revision' => 'esp8266-pwm-v1',
                'flash_defaults' => self::flashDefaultsForChip('ESP8266'),
                'builtin' => true,
            ],
            'lynx_poolman' => [
                'device_type' => 'lynx_poolman',
                'label' => 'Lynx PoolMan',
                'github_owner' => self::DEFAULT_OWNER,
                'github_repo' => 'Lynx-PoolMan-2026-Firmware',
                'bin_prefix' => 'lynx-poolman-esp32s3-',
                'hw_revision' => 'esp32s3-poolman-v1',
                'flash_defaults' => self::flashDefaultsForChip('ESP32-S3'),
                'builtin' => true,
            ],
        ];
    }

    /**
     * Ordered list of repository entries currently searched.
     *
     * @return list<array<string, mixed>>
     */
    public static function list(): array
    {
        $stored = self::readStored();
        if ($stored !== null) {
            return $stored;
        }
        return array_values(self::seededDefaults());
    }

    /** @return list<string> */
    public static function deviceTypes(): array
    {
        $types = [];
        foreach (self::list() as $row) {
            $t = (string) ($row['device_type'] ?? '');
            if ($t !== '') {
                $types[] = $t;
            }
        }
        return $types;
    }

    /** @return array<string, mixed>|null */
    public static function get(string $deviceType): ?array
    {
        foreach (self::list() as $row) {
            if (($row['device_type'] ?? '') === $deviceType) {
                return $row;
            }
        }
        return null;
    }

    /**
     * @param array<string, mixed> $input
     * @return array{item: array<string, mixed>, items: list<array<string, mixed>>}
     */
    public static function add(array $input, ?string $actorUserId = null): array
    {
        $item = self::normalizeInput($input, allowUpdate: false);
        $items = self::listMutable();
        foreach ($items as $row) {
            if (($row['device_type'] ?? '') === $item['device_type']) {
                throw new \InvalidArgumentException(
                    'A firmware repository for device_type ' . $item['device_type'] . ' already exists'
                );
            }
        }
        $items[] = $item;
        self::write($items, $actorUserId);
        return ['item' => $item, 'items' => $items];
    }

    /**
     * @return array{removed: array<string, mixed>, items: list<array<string, mixed>>}
     */
    public static function remove(string $deviceType, ?string $actorUserId = null): array
    {
        $deviceType = strtolower(trim($deviceType));
        $items = self::listMutable();
        $removed = null;
        $next = [];
        foreach ($items as $row) {
            if (($row['device_type'] ?? '') === $deviceType) {
                $removed = $row;
                continue;
            }
            $next[] = $row;
        }
        if ($removed === null) {
            throw new \InvalidArgumentException('Firmware repository not found for device_type ' . $deviceType);
        }
        self::write($next, $actorUserId);
        return ['removed' => $removed, 'items' => $next];
    }

    /**
     * Reset catalog to built-in defaults (config overrides applied).
     *
     * @return list<array<string, mixed>>
     */
    public static function resetToDefaults(?string $actorUserId = null): array
    {
        $items = array_values(self::seededDefaults());
        self::write($items, $actorUserId);
        return $items;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function listMutable(): array
    {
        $stored = self::readStored();
        if ($stored !== null) {
            return $stored;
        }
        return array_values(self::seededDefaults());
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function seededDefaults(): array
    {
        $catalog = self::builtinCatalog();
        $globalOwner = trim((string) Config::get('firmware.github_owner', self::DEFAULT_OWNER));
        if ($globalOwner === '') {
            $globalOwner = self::DEFAULT_OWNER;
        }

        foreach ($catalog as $type => &$row) {
            $row['github_owner'] = $globalOwner;
            if ($type === 'lynx_led') {
                $legacyRepo = trim((string) Config::get('firmware.github_repo', $row['github_repo']));
                if ($legacyRepo !== '') {
                    $row['github_repo'] = $legacyRepo;
                }
            }
            $override = Config::get('firmware.repos.' . $type, null);
            if (is_array($override)) {
                foreach (['github_owner', 'github_repo', 'bin_prefix', 'hw_revision', 'label'] as $key) {
                    if (isset($override[$key]) && is_string($override[$key]) && trim($override[$key]) !== '') {
                        $row[$key] = trim($override[$key]);
                    }
                }
                if (isset($override['flash_defaults']) && is_array($override['flash_defaults'])) {
                    $row['flash_defaults'] = array_replace(
                        $row['flash_defaults'],
                        $override['flash_defaults']
                    );
                }
            }
        }
        unset($row);

        return $catalog;
    }

    /**
     * @return list<array<string, mixed>>|null null when no persisted row yet
     */
    private static function readStored(): ?array
    {
        try {
            $pdo = Database::pdo();
        } catch (Throwable) {
            return null;
        }

        try {
            $stmt = $pdo->prepare('SELECT value_json FROM app_settings WHERE `key` = :key LIMIT 1');
            $stmt->execute([':key' => self::SETTINGS_KEY]);
            $raw = $stmt->fetchColumn();
        } catch (PDOException) {
            return null;
        }

        if ($raw === false || $raw === null) {
            return null;
        }
        $decoded = json_decode((string) $raw, true);
        if (!is_array($decoded)) {
            return null;
        }
        $items = $decoded['items'] ?? null;
        if (!is_array($items)) {
            return null;
        }

        $out = [];
        foreach ($items as $row) {
            if (!is_array($row)) {
                continue;
            }
            $normalized = self::tryNormalizeStored($row);
            if ($normalized !== null) {
                $out[] = $normalized;
            }
        }
        return $out;
    }

    /**
     * @param list<array<string, mixed>> $items
     */
    private static function write(array $items, ?string $actorUserId): void
    {
        $pdo = Database::pdo();
        $now = (int) round(microtime(true) * 1000);
        $payload = json_encode(['items' => array_values($items)], JSON_UNESCAPED_SLASHES);
        if ($payload === false) {
            throw new \RuntimeException('Failed to encode firmware repositories');
        }

        $stmt = $pdo->prepare(
            'INSERT INTO app_settings (`key`, value_json, updated_at, updated_by)
             VALUES (:key, CAST(:value AS JSON), :updated_at, :updated_by)
             ON DUPLICATE KEY UPDATE
               value_json = VALUES(value_json),
               updated_at = VALUES(updated_at),
               updated_by = VALUES(updated_by)'
        );
        $stmt->execute([
            ':key' => self::SETTINGS_KEY,
            ':value' => $payload,
            ':updated_at' => $now,
            ':updated_by' => $actorUserId,
        ]);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private static function normalizeInput(array $input, bool $allowUpdate): array
    {
        $deviceType = strtolower(trim((string) ($input['device_type'] ?? '')));
        if (!preg_match('/^[a-z][a-z0-9_]{1,31}$/', $deviceType)) {
            throw new \InvalidArgumentException(
                'device_type must be 2–32 chars: lowercase letter, then letters/digits/underscore'
            );
        }

        $label = trim((string) ($input['label'] ?? ''));
        if ($label === '') {
            $label = $deviceType;
        }
        if (strlen($label) > 64) {
            throw new \InvalidArgumentException('label must be at most 64 characters');
        }

        $owner = trim((string) ($input['github_owner'] ?? $input['owner'] ?? ''));
        $repo = trim((string) ($input['github_repo'] ?? $input['repo'] ?? ''));
        if ($owner === '' || $repo === '') {
            // Accept owner/repo combined.
            $full = trim((string) ($input['full_name'] ?? ''));
            if (str_contains($full, '/')) {
                [$owner, $repo] = array_map('trim', explode('/', $full, 2));
            }
        }
        if (!preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9]|-(?=[A-Za-z0-9])){0,38}$/', $owner)) {
            throw new \InvalidArgumentException('github_owner is invalid');
        }
        if (!preg_match('/^[A-Za-z0-9._-]{1,100}$/', $repo)) {
            throw new \InvalidArgumentException('github_repo is invalid');
        }

        $binPrefix = trim((string) ($input['bin_prefix'] ?? ''));
        if ($binPrefix === '') {
            throw new \InvalidArgumentException('bin_prefix is required (e.g. lynx-led-esp8266-)');
        }
        if (!preg_match('/^[A-Za-z0-9._-]{1,64}$/', $binPrefix)) {
            throw new \InvalidArgumentException('bin_prefix format is invalid');
        }

        $hwRevision = trim((string) ($input['hw_revision'] ?? ''));
        if ($hwRevision === '') {
            $hwRevision = $deviceType . '-v1';
        }
        if (strlen($hwRevision) > 64) {
            throw new \InvalidArgumentException('hw_revision must be at most 64 characters');
        }

        $chip = trim((string) ($input['chip'] ?? ''));
        if ($chip === '' && isset($input['flash_defaults']) && is_array($input['flash_defaults'])) {
            $chip = trim((string) ($input['flash_defaults']['chip'] ?? ''));
        }
        if ($chip === '') {
            // Infer from device_type / bin prefix so PoolMan stays ESP32 even in older stored rows.
            if (
                str_contains($deviceType, 'poolman')
                || str_contains(strtolower($binPrefix), 'esp32')
                || str_contains(strtolower($hwRevision), 'esp32')
            ) {
                $chip = 'ESP32-S3';
            } else {
                $chip = 'ESP8266';
            }
        }
        $flashDefaults = self::flashDefaultsForChip($chip);
        if (isset($input['flash_defaults']) && is_array($input['flash_defaults'])) {
            // Allow mode/freq/size/baud overrides only — never demote ESP32 multipart layout.
            foreach (['flash_mode', 'flash_freq', 'flash_size', 'baudrate', 'upload_baudrate', 'board'] as $key) {
                if (array_key_exists($key, $input['flash_defaults'])) {
                    $flashDefaults[$key] = $input['flash_defaults'][$key];
                }
            }
        }

        $builtinKeys = array_keys(self::builtinCatalog());
        return [
            'device_type' => $deviceType,
            'label' => $label,
            'github_owner' => $owner,
            'github_repo' => $repo,
            'bin_prefix' => $binPrefix,
            'hw_revision' => $hwRevision,
            'flash_defaults' => $flashDefaults,
            'builtin' => in_array($deviceType, $builtinKeys, true),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    private static function tryNormalizeStored(array $row): ?array
    {
        try {
            $normalized = self::normalizeInput($row, allowUpdate: true);
            if (isset($row['builtin'])) {
                $normalized['builtin'] = (bool) $row['builtin'];
            }
            return $normalized;
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /** @return array<string, mixed> */
    public static function flashDefaultsForChip(string $chip): array
    {
        $chipNorm = strtoupper(trim($chip));
        if (
            str_contains($chipNorm, 'ESP32')
            || str_contains($chipNorm, 'S3')
            || $chipNorm === 'ESP32-S3'
        ) {
            return [
                'chip' => 'ESP32-S3',
                'board' => 'esp32-s3-devkitc-1',
                // keep = do not rewrite bootloader header (release images are DIO@80m/16MB).
                'flash_mode' => 'keep',
                'flash_freq' => 'keep',
                'flash_size' => 'keep',
                // App image offset (PlatformIO firmware.bin). USB flash uses multipart.
                'flash_offset' => '0x10000',
                'flash_layout' => 'esp32-multipart',
                'baudrate' => 115200,
                'upload_baudrate' => 921600,
                'boot_note' =>
                    'ESP32-S3 USB flash writes bootloader@0x0 + partitions@0x8000 + '
                    . 'boot_app0@0xe000 + app@0x10000 (same as PlatformIO). '
                    . 'Flash mode/freq/size stay "keep" so esptool-js does not patch the '
                    . 'bootloader header (forcing qio bricked PoolMan TFT to black/white). '
                    . 'Do not flash the OTA app .bin alone at 0x0 — that bricks the boot path. '
                    . 'If connect stalls, hold BOOT and tap RESET, then retry.',
                'parts' => [
                    ['name' => 'bootloader.bin', 'offset' => '0x0'],
                    ['name' => 'partitions.bin', 'offset' => '0x8000'],
                    ['name' => 'boot_app0.bin', 'offset' => '0xe000'],
                    // App asset name comes from the release (bin_prefix + version).
                    ['name' => '__app__', 'offset' => '0x10000'],
                ],
            ];
        }

        return [
            'chip' => 'ESP8266',
            'board' => 'nodemcuv2',
            'flash_mode' => 'dio',
            'flash_freq' => '40m',
            'flash_size' => '4MB',
            'flash_offset' => '0x0',
            'flash_layout' => 'single',
            'baudrate' => 115200,
            'upload_baudrate' => 921600,
            'boot_note' =>
                'Most NodeMCU boards auto-enter bootloader via DTR/RTS. '
                . 'If connect fails, hold FLASH (GPIO0) and tap RESET, then retry.',
        ];
    }
}
