<?php
declare(strict_types=1);

namespace Lynx;

use Throwable;

/**
 * Global auto-OTA policy stored in app_settings (ota.auto).
 */
final class OtaAutoSettings
{
    public const SETTINGS_KEY = 'ota.auto';

    /**
     * @return array{enabled: bool, allow_prerelease: bool, min_interval_ms: int, github_cache_ttl_ms: int}
     */
    public static function get(): array
    {
        $defaults = self::defaults();
        $stored = self::readStored();
        if ($stored === null) {
            return $defaults;
        }
        return [
            'enabled' => array_key_exists('enabled', $stored)
                ? (bool) $stored['enabled']
                : $defaults['enabled'],
            'allow_prerelease' => array_key_exists('allow_prerelease', $stored)
                ? (bool) $stored['allow_prerelease']
                : $defaults['allow_prerelease'],
            'min_interval_ms' => isset($stored['min_interval_ms'])
                ? max(60_000, (int) $stored['min_interval_ms'])
                : $defaults['min_interval_ms'],
            'github_cache_ttl_ms' => isset($stored['github_cache_ttl_ms'])
                ? max(60_000, (int) $stored['github_cache_ttl_ms'])
                : $defaults['github_cache_ttl_ms'],
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{enabled: bool, allow_prerelease: bool, min_interval_ms: int, github_cache_ttl_ms: int}
     */
    public static function put(array $input, ?string $actorUserId = null): array
    {
        $current = self::get();
        if (array_key_exists('enabled', $input)) {
            $current['enabled'] = self::truthy($input['enabled']);
        }
        if (array_key_exists('allow_prerelease', $input)) {
            $current['allow_prerelease'] = self::truthy($input['allow_prerelease']);
        }
        if (array_key_exists('min_interval_ms', $input) && is_numeric($input['min_interval_ms'])) {
            $current['min_interval_ms'] = max(60_000, (int) $input['min_interval_ms']);
        }
        if (array_key_exists('github_cache_ttl_ms', $input) && is_numeric($input['github_cache_ttl_ms'])) {
            $current['github_cache_ttl_ms'] = max(60_000, (int) $input['github_cache_ttl_ms']);
        }
        self::write($current, $actorUserId);
        return $current;
    }

    /**
     * @return array{enabled: bool, allow_prerelease: bool, min_interval_ms: int, github_cache_ttl_ms: int}
     */
    public static function defaults(): array
    {
        $enabled = Config::get('ota.auto_check_enabled', true);
        $allowPre = Config::get('ota.allow_prerelease', false);
        $minInterval = (int) Config::get('ota.auto_check_min_interval_ms', 21_600_000);
        $cacheTtl = (int) Config::get('ota.github_cache_ttl_ms', 3_600_000);
        return [
            'enabled' => self::truthy($enabled),
            'allow_prerelease' => self::truthy($allowPre),
            'min_interval_ms' => max(60_000, $minInterval > 0 ? $minInterval : 21_600_000),
            'github_cache_ttl_ms' => max(60_000, $cacheTtl > 0 ? $cacheTtl : 3_600_000),
        ];
    }

    /** @return array<string, mixed>|null */
    private static function readStored(): ?array
    {
        try {
            $pdo = Database::pdo();
            $stmt = $pdo->prepare('SELECT value_json FROM app_settings WHERE `key` = :key LIMIT 1');
            $stmt->execute([':key' => self::SETTINGS_KEY]);
            $raw = $stmt->fetchColumn();
        } catch (Throwable) {
            return null;
        }
        if ($raw === false || $raw === null) {
            return null;
        }
        $decoded = json_decode((string) $raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    /** @param array<string, mixed> $value */
    private static function write(array $value, ?string $actorUserId): void
    {
        $pdo = Database::pdo();
        $now = (int) round(microtime(true) * 1000);
        $payload = json_encode($value, JSON_UNESCAPED_SLASHES);
        if ($payload === false) {
            throw new \RuntimeException('Failed to encode ota.auto settings');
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
}
