<?php
declare(strict_types=1);

namespace Lynx;

/**
 * First-class product-type axis for Lynx Devices (identity / cmd / state / admin).
 *
 * Built-in keys are always valid. Additional keys become valid when added to the
 * editable firmware repository catalog (FirmwareReposStore) — that is how
 * garden watering, future pool controllers, etc. join the platform without a
 * schema change.
 */
final class DeviceTypes
{
    public const LED = 'lynx_led';
    public const POOLMAN = 'lynx_poolman';
    /** Garden watering / Lynx Automation product (Green Thumb). */
    public const GREEN_THUMB = 'lynx_green_thumb';

    /** Default when clients omit device_type. */
    public const DEFAULT = self::LED;

    /**
     * Ops every product may receive (LED surface + platform ops).
     * Non-LED firmware may ignore LED-specific ops.
     *
     * @var list<string>
     */
    public const COMMON_OPS = [
        'set_levels',
        'recall_preset',
        'set_master',
        'set_power',
        'set_fade',
        'set_colour_cycle',
        'ota_nudge',
        'ping',
    ];

    /**
     * Built-in product metadata. Labels for catalog-only types fall back to
     * FirmwareReposStore / key inflection.
     *
     * @var array<string, array{
     *   label: string,
     *   serial_prefix: string,
     *   ops: list<string>,
     *   raw_state: bool
     * }>
     */
    private const BUILTINS = [
        self::LED => [
            'label' => 'Lynx LED DRIVER',
            'serial_prefix' => 'LYNX-',
            'ops' => [],
            'raw_state' => false,
        ],
        self::POOLMAN => [
            'label' => 'Lynx PoolMan',
            'serial_prefix' => 'PMAN-',
            'ops' => [
                'set_pump',
                'set_solar',
                'set_light',
                'set_name',
                'set_location',
                'set_timezone',
            ],
            'raw_state' => true,
        ],
        self::GREEN_THUMB => [
            'label' => 'Lynx Green Thumb',
            'serial_prefix' => 'GTHB-',
            'ops' => [
                'set_name',
                'set_location',
            ],
            'raw_state' => true,
        ],
        // Alias / future keys join via firmware catalog:
        // lynx_garden / lynx_watering — same Automation / Green Thumb family
        // lynx_pool — additional pool controllers beyond PoolMan
    ];

    /** @return list<string> */
    public static function builtins(): array
    {
        return array_keys(self::BUILTINS);
    }

    /**
     * All known product keys: built-ins ∪ firmware catalog.
     *
     * @return list<string>
     */
    public static function known(): array
    {
        $types = self::builtins();
        try {
            foreach (FirmwareReposStore::deviceTypes() as $t) {
                $t = strtolower(trim((string) $t));
                if ($t !== '' && !in_array($t, $types, true)) {
                    $types[] = $t;
                }
            }
        } catch (\Throwable) {
            // DB unavailable during early bootstrap — fall back to built-ins.
        }
        return $types;
    }

    public static function isKnown(string $deviceType): bool
    {
        $deviceType = self::normalize($deviceType);
        return $deviceType !== '' && in_array($deviceType, self::known(), true);
    }

    public static function normalize(string $deviceType): string
    {
        return strtolower(trim($deviceType));
    }

    /**
     * Normalize register/body input; empty → DEFAULT.
     */
    public static function normalizeOrDefault(?string $deviceType): string
    {
        if ($deviceType === null) {
            return self::DEFAULT;
        }
        $t = self::normalize($deviceType);
        return $t !== '' ? $t : self::DEFAULT;
    }

    public static function productLabel(string $deviceType): string
    {
        $deviceType = self::normalize($deviceType);
        if (isset(self::BUILTINS[$deviceType])) {
            return self::BUILTINS[$deviceType]['label'];
        }
        $repo = null;
        try {
            $repo = FirmwareReposStore::get($deviceType);
        } catch (\Throwable) {
            $repo = null;
        }
        if (is_array($repo) && isset($repo['label']) && is_string($repo['label']) && trim($repo['label']) !== '') {
            return trim($repo['label']);
        }
        return self::labelFromKey($deviceType);
    }

    /**
     * Allowed command ops for enqueue (COMMON ∪ type-specific).
     *
     * @return list<string>
     */
    public static function allowedOps(string $deviceType): array
    {
        $deviceType = self::normalize($deviceType);
        $ops = self::COMMON_OPS;
        $extra = self::BUILTINS[$deviceType]['ops'] ?? [];
        if ($extra !== []) {
            $ops = array_values(array_unique(array_merge($ops, $extra)));
        }
        return $ops;
    }

    /**
     * Whether GET state should include top-level raw_state (device POST body).
     * Built-ins declare it; other known product types default to true so new
     * controllers (garden, pool, …) can publish structured telemetry without
     * an API change. LED keeps the channel-centric contract only.
     */
    public static function exposesRawState(string $deviceType): bool
    {
        $deviceType = self::normalize($deviceType);
        if ($deviceType === '' || $deviceType === self::LED) {
            return false;
        }
        if (isset(self::BUILTINS[$deviceType])) {
            return (bool) self::BUILTINS[$deviceType]['raw_state'];
        }
        return true;
    }

    public static function serialPrefix(string $deviceType): string
    {
        $deviceType = self::normalize($deviceType);
        if (isset(self::BUILTINS[$deviceType]['serial_prefix'])) {
            return self::BUILTINS[$deviceType]['serial_prefix'];
        }
        // lynx_garden_water → GARD- (first 4 alnum of last segment)
        $parts = explode('_', $deviceType);
        $tail = $parts !== [] ? (string) end($parts) : 'LYNX';
        $alnum = preg_replace('/[^A-Z0-9]/', '', strtoupper($tail)) ?? 'LYNX';
        $alnum = substr($alnum !== '' ? $alnum : 'LYNX', 0, 4);
        return str_pad($alnum, 4, 'X') . '-';
    }

    /**
     * Catalog rows for admin inventory / health (built-ins ∪ firmware repos).
     *
     * @return list<array{device_type: string, label: string, builtin: bool, raw_state: bool}>
     */
    public static function catalog(): array
    {
        $rows = [];
        $seen = [];
        foreach (self::known() as $type) {
            if (isset($seen[$type])) {
                continue;
            }
            $seen[$type] = true;
            $rows[] = [
                'device_type' => $type,
                'label' => self::productLabel($type),
                'builtin' => isset(self::BUILTINS[$type]),
                'raw_state' => self::exposesRawState($type),
            ];
        }
        return $rows;
    }

    private static function labelFromKey(string $deviceType): string
    {
        if ($deviceType === '') {
            return 'Lynx Device';
        }
        $parts = explode('_', $deviceType);
        if ($parts !== [] && strtolower($parts[0]) === 'lynx') {
            array_shift($parts);
        }
        $words = array_map(static function (string $p): string {
            return $p === '' ? '' : strtoupper($p[0]) . strtolower(substr($p, 1));
        }, $parts);
        $tail = trim(implode(' ', array_filter($words)));
        return $tail !== '' ? 'Lynx ' . $tail : 'Lynx Device';
    }
}
