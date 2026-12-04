<?php
declare(strict_types=1);

namespace Lynx;

final class Config
{
    /** @var array<string, mixed> */
    private static array $data = [];

    public static function load(string $root): void
    {
        $example = $root . '/config/config.example.php';
        $local = $root . '/config/config.local.php';

        $base = is_file($example) ? require $example : [];
        $override = is_file($local) ? require $local : [];

        if (!is_array($base)) {
            $base = [];
        }
        if (!is_array($override)) {
            $override = [];
        }

        self::$data = array_replace_recursive($base, $override);

        // Env vars win over file values for DB + app base.
        foreach ([
            'LYNX_APP_BASE' => ['app_base'],
            'LYNX_ENV' => ['env'],
            'LYNX_DB_HOST' => ['db', 'host'],
            'LYNX_DB_NAME' => ['db', 'name'],
            'LYNX_DB_USER' => ['db', 'user'],
            'LYNX_DB_PASS' => ['db', 'pass'],
        ] as $env => $path) {
            $val = getenv($env);
            if ($val === false || $val === '') {
                continue;
            }
            if (count($path) === 1) {
                self::$data[$path[0]] = $val;
            } else {
                self::$data[$path[0]][$path[1]] = $val;
            }
        }

        $port = getenv('LYNX_DB_PORT');
        if ($port !== false && $port !== '') {
            self::$data['db']['port'] = (int) $port;
        }
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $parts = explode('.', $key);
        $cur = self::$data;
        foreach ($parts as $part) {
            if (!is_array($cur) || !array_key_exists($part, $cur)) {
                return $default;
            }
            $cur = $cur[$part];
        }
        return $cur;
    }

    /** @return array<string, mixed> */
    public static function all(): array
    {
        return self::$data;
    }
}
