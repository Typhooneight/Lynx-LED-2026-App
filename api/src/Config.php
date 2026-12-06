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

        // Env vars win over file values for DB + app base + OAuth.
        foreach ([
            'LYNX_APP_BASE' => ['app_base'],
            'LYNX_ENV' => ['env'],
            'LYNX_DB_HOST' => ['db', 'host'],
            'LYNX_DB_NAME' => ['db', 'name'],
            'LYNX_DB_USER' => ['db', 'user'],
            'LYNX_DB_PASS' => ['db', 'pass'],
            'LYNX_OAUTH_STATE_SECRET' => ['oauth', 'state_secret'],
            'LYNX_GOOGLE_CLIENT_ID' => ['oauth', 'google', 'client_id'],
            'LYNX_GOOGLE_CLIENT_SECRET' => ['oauth', 'google', 'client_secret'],
            'LYNX_GOOGLE_REDIRECT_URI' => ['oauth', 'google', 'redirect_uri'],
            'LYNX_GOOGLE_IOS_CLIENT_ID' => ['oauth', 'google', 'ios_client_id'],
            'LYNX_APPLE_CLIENT_ID' => ['oauth', 'apple', 'client_id'],
            'LYNX_APPLE_TEAM_ID' => ['oauth', 'apple', 'team_id'],
            'LYNX_APPLE_KEY_ID' => ['oauth', 'apple', 'key_id'],
            'LYNX_APPLE_PRIVATE_KEY' => ['oauth', 'apple', 'private_key'],
            'LYNX_APPLE_PRIVATE_KEY_PATH' => ['oauth', 'apple', 'private_key_path'],
            'LYNX_APPLE_REDIRECT_URI' => ['oauth', 'apple', 'redirect_uri'],
            'LYNX_APPLE_IOS_BUNDLE_ID' => ['oauth', 'apple', 'ios_bundle_id'],
        ] as $env => $path) {
            $val = getenv($env);
            if ($val === false || $val === '') {
                continue;
            }
            self::setPath($path, $val);
        }

        $port = getenv('LYNX_DB_PORT');
        if ($port !== false && $port !== '') {
            self::$data['db']['port'] = (int) $port;
        }
    }

    /** @param list<string> $path */
    private static function setPath(array $path, mixed $val): void
    {
        $ref = &self::$data;
        $last = count($path) - 1;
        foreach ($path as $i => $part) {
            if ($i === $last) {
                $ref[$part] = $val;
                return;
            }
            if (!isset($ref[$part]) || !is_array($ref[$part])) {
                $ref[$part] = [];
            }
            $ref = &$ref[$part];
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
