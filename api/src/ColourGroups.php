<?php
declare(strict_types=1);

namespace Lynx;

/**
 * RGB / RGBW colour-group helpers (architecture §7a).
 * mode static|cycle; power-restore uses last static levels only (firmware).
 */
final class ColourGroups
{
    public const MAX_GROUPS = 8;
    public const MAX_PALETTE = 16;
    public const MIN_PERIOD_MS = 100;
    public const MAX_PERIOD_MS = 600_000;

    /**
     * @param mixed $groups
     * @param bool $keepPaletteOnStatic When true, Settings may store a default palette while mode=static.
     * @return list<array<string, mixed>>
     */
    public static function normalizeList($groups, bool $keepPaletteOnStatic = true): array
    {
        if (!is_array($groups)) {
            Response::error('invalid_body', 'colour_groups must be an array', 400);
        }
        if (count($groups) > self::MAX_GROUPS) {
            Response::error('invalid_body', 'at most ' . self::MAX_GROUPS . ' colour groups', 400);
        }

        $out = [];
        $seenIds = [];
        $usedChannels = [];

        foreach ($groups as $i => $raw) {
            if (!is_array($raw)) {
                Response::error('invalid_body', "colour_groups[{$i}] must be an object", 400);
            }
            $group = self::normalizeOne($raw, $i, $keepPaletteOnStatic);
            $id = (string) $group['id'];
            if (isset($seenIds[$id])) {
                Response::error('invalid_body', "duplicate colour group id \"{$id}\"", 400);
            }
            $seenIds[$id] = true;

            foreach ($group['channels'] as $ch) {
                if (isset($usedChannels[$ch])) {
                    Response::error(
                        'invalid_body',
                        "channel {$ch} is already used by group \"{$usedChannels[$ch]}\"",
                        400
                    );
                }
                $usedChannels[$ch] = $id;
            }
            $out[] = $group;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    public static function normalizeOne(array $raw, int|string $index = 0, bool $keepPaletteOnStatic = true): array
    {
        $id = isset($raw['id']) ? trim((string) $raw['id']) : '';
        if ($id === '' || strlen($id) > 64) {
            Response::error('invalid_body', "colour_groups[{$index}].id must be 1..64 chars", 400);
        }
        if (!preg_match('/^[A-Za-z0-9_\-]+$/', $id)) {
            Response::error(
                'invalid_body',
                "colour_groups[{$index}].id must be alphanumeric, underscore, or hyphen",
                400
            );
        }

        $kind = isset($raw['kind']) ? strtolower(trim((string) $raw['kind'])) : '';
        if (!in_array($kind, ['rgb', 'rgbw'], true)) {
            Response::error('invalid_body', "colour_groups[{$index}].kind must be rgb or rgbw", 400);
        }
        $expectedLen = $kind === 'rgb' ? 3 : 4;

        $channels = $raw['channels'] ?? null;
        if (!is_array($channels) || count($channels) !== $expectedLen) {
            Response::error(
                'invalid_body',
                "colour_groups[{$index}].channels must be {$expectedLen} ints (0..15)",
                400
            );
        }
        $normChannels = [];
        $localSeen = [];
        foreach ($channels as $ch) {
            if (!is_int($ch) && !is_numeric($ch)) {
                Response::error('invalid_body', "colour_groups[{$index}].channels must be integers", 400);
            }
            $v = (int) $ch;
            if ($v < 0 || $v > 15) {
                Response::error('invalid_body', "colour_groups[{$index}].channels must be 0..15", 400);
            }
            if (isset($localSeen[$v])) {
                Response::error('invalid_body', "colour_groups[{$index}] has duplicate channel index", 400);
            }
            $localSeen[$v] = true;
            $normChannels[] = $v;
        }

        $mode = isset($raw['mode']) ? strtolower(trim((string) $raw['mode'])) : 'static';
        if (!in_array($mode, ['static', 'cycle'], true)) {
            Response::error('invalid_body', "colour_groups[{$index}].mode must be static or cycle", 400);
        }

        $periodMs = null;
        $palette = null;

        if ($mode === 'cycle') {
            if (!array_key_exists('period_ms', $raw) || (!is_int($raw['period_ms']) && !is_numeric($raw['period_ms']))) {
                Response::error('invalid_body', "colour_groups[{$index}].period_ms is required for cycle", 400);
            }
            $periodMs = (int) $raw['period_ms'];
            if ($periodMs < self::MIN_PERIOD_MS || $periodMs > self::MAX_PERIOD_MS) {
                Response::error(
                    'invalid_body',
                    'period_ms must be ' . self::MIN_PERIOD_MS . '..' . self::MAX_PERIOD_MS,
                    400
                );
            }

            $paletteRaw = $raw['palette'] ?? null;
            if (!is_array($paletteRaw)) {
                Response::error('invalid_body', "colour_groups[{$index}].palette must be an array for cycle", 400);
            }
            if (count($paletteRaw) < 1) {
                Response::error('invalid_body', "colour_groups[{$index}].palette needs at least one colour", 400);
            }
            if (count($paletteRaw) > self::MAX_PALETTE) {
                Response::error(
                    'invalid_body',
                    "colour_groups[{$index}].palette max " . self::MAX_PALETTE . ' colours',
                    400
                );
            }
            $palette = [];
            foreach ($paletteRaw as $pi => $entry) {
                $palette[] = self::normalizePaletteEntry($entry, $expectedLen, "{$index}.palette[{$pi}]");
            }
        } else {
            // static: period/palette cleared (architecture: presets/static snapshots)
            if (array_key_exists('period_ms', $raw) && $raw['period_ms'] !== null) {
                if (!is_int($raw['period_ms']) && !is_numeric($raw['period_ms'])) {
                    Response::error('invalid_body', "colour_groups[{$index}].period_ms must be int or null", 400);
                }
                // Ignore non-null period on static — force null for storage clarity.
            }
            if (
                $keepPaletteOnStatic
                && array_key_exists('palette', $raw)
                && $raw['palette'] !== null
                && is_array($raw['palette'])
            ) {
                $paletteRaw = $raw['palette'];
                if (count($paletteRaw) > self::MAX_PALETTE) {
                    Response::error(
                        'invalid_body',
                        "colour_groups[{$index}].palette max " . self::MAX_PALETTE . ' colours',
                        400
                    );
                }
                $palette = [];
                foreach ($paletteRaw as $pi => $entry) {
                    $palette[] = self::normalizePaletteEntry($entry, $expectedLen, "{$index}.palette[{$pi}]");
                }
            }
        }

        return [
            'id' => $id,
            'kind' => $kind,
            'channels' => $normChannels,
            'mode' => $mode,
            'period_ms' => $periodMs,
            'palette' => $palette,
        ];
    }

    /**
     * Apply a cycle/static command onto an existing group list.
     *
     * @param list<array<string, mixed>> $groups
     * @param array<string, mixed> $payload
     * @return list<array<string, mixed>>
     */
    public static function applyCyclePayload(array $groups, array $payload): array
    {
        $groupId = isset($payload['group_id']) ? trim((string) $payload['group_id']) : '';
        if ($groupId === '') {
            Response::error('invalid_body', 'group_id is required', 400);
        }

        $mode = isset($payload['mode']) ? strtolower(trim((string) $payload['mode'])) : '';
        if (!in_array($mode, ['static', 'cycle'], true)) {
            Response::error('invalid_body', 'mode must be static or cycle', 400);
        }

        $found = false;
        $out = [];
        foreach ($groups as $g) {
            if ((string) ($g['id'] ?? '') !== $groupId) {
                $out[] = $g;
                continue;
            }
            $found = true;
            $merged = $g;
            $merged['mode'] = $mode;
            if ($mode === 'cycle') {
                if (!array_key_exists('period_ms', $payload)) {
                    Response::error('invalid_body', 'period_ms is required when mode=cycle', 400);
                }
                $merged['period_ms'] = $payload['period_ms'];
                if (!array_key_exists('palette', $payload)) {
                    Response::error('invalid_body', 'palette is required when mode=cycle', 400);
                }
                $merged['palette'] = $payload['palette'];
            } else {
                $merged['period_ms'] = null;
                // Keep last palette for UI convenience when stopping.
                if (array_key_exists('palette', $payload)) {
                    $merged['palette'] = $payload['palette'];
                }
            }
            $out[] = self::normalizeOne($merged, $groupId, true);
        }

        if (!$found) {
            Response::error('not_found', "colour group \"{$groupId}\" not configured", 404);
        }

        return $out;
    }

    /**
     * Force every group to static (preset recall / stop-all).
     *
     * @param list<array<string, mixed>> $groups
     * @return array{groups: list<array<string, mixed>>, stopped: list<string>}
     */
    public static function stopAllCycles(array $groups): array
    {
        $stopped = [];
        $out = [];
        foreach ($groups as $g) {
            if (!is_array($g) || !isset($g['id'])) {
                continue;
            }
            $mode = isset($g['mode']) ? strtolower((string) $g['mode']) : 'static';
            $id = (string) $g['id'];
            if ($mode === 'cycle') {
                $stopped[] = $id;
            }
            $g['mode'] = 'static';
            $g['period_ms'] = null;
            // Keep palette for Levels UI re-enable.
            $out[] = $g;
        }
        return ['groups' => $out, 'stopped' => array_values(array_filter($stopped))];
    }

    /**
     * @param mixed $entry
     * @return list<int>
     */
    private static function normalizePaletteEntry($entry, int $len, string $label): array
    {
        if (!is_array($entry) || count($entry) !== $len) {
            Response::error('invalid_body', "{$label} must be {$len} ints (0..4095)", 400);
        }
        $vals = [];
        foreach ($entry as $c) {
            if (!is_int($c) && !is_numeric($c)) {
                Response::error('invalid_body', "{$label} values must be integers", 400);
            }
            $v = (int) $c;
            if ($v < 0 || $v > 4095) {
                Response::error('invalid_body', "{$label} values must be 0..4095", 400);
            }
            $vals[] = $v;
        }
        return $vals;
    }

    /**
     * Load colour_groups_json from device_state (empty list if missing).
     *
     * @return list<array<string, mixed>>
     */
    public static function loadForDevice(\PDO $pdo, string $deviceId): array
    {
        $stmt = $pdo->prepare(
            'SELECT colour_groups_json FROM device_state WHERE device_id = :id LIMIT 1'
        );
        $stmt->execute([':id' => $deviceId]);
        $raw = $stmt->fetchColumn();
        if ($raw === false || $raw === null) {
            return [];
        }
        $decoded = json_decode((string) $raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Upsert colour_groups_json without clobbering other state fields.
     *
     * @param list<array<string, mixed>> $groups
     */
    public static function saveForDevice(\PDO $pdo, string $deviceId, array $groups, int $nowMs): void
    {
        $json = json_encode(array_values($groups), JSON_UNESCAPED_SLASHES);
        $emptyChannels = json_encode(array_fill(0, 16, 0), JSON_UNESCAPED_SLASHES);

        $upd = $pdo->prepare(
            'INSERT INTO device_state
                (device_id, master_level, power_on, active_preset, fade_ms,
                 channels_json, channel_names_json, colour_groups_json, raw_state_json, updated_at)
             VALUES
                (:device_id, 100, 0, NULL, 1000,
                 :channels_json, NULL, :colour_groups_json, NULL, :updated_at)
             ON DUPLICATE KEY UPDATE
                colour_groups_json = VALUES(colour_groups_json),
                updated_at = VALUES(updated_at)'
        );
        $upd->execute([
            ':device_id' => $deviceId,
            ':channels_json' => $emptyChannels,
            ':colour_groups_json' => $json,
            ':updated_at' => $nowMs,
        ]);
    }
}
