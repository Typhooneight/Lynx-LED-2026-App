<?php
declare(strict_types=1);

namespace Lynx;

final class Request
{
    /** @var array<string, string> */
    private static array $routeParams = [];

    /** @param array<string, string> $params */
    public static function setRouteParams(array $params): void
    {
        self::$routeParams = $params;
    }

    public static function routeParam(string $name, ?string $default = null): ?string
    {
        return self::$routeParams[$name] ?? $default;
    }

    /** @return array<string, mixed> */
    public static function jsonBody(): array
    {
        $raw = file_get_contents('php://input');
        if ($raw === false || trim($raw) === '') {
            return [];
        }
        if (strlen($raw) > 8192) {
            Response::error('payload_too_large', 'Request body too large', 413);
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    public static function bearerToken(): ?string
    {
        $header = $_SERVER['HTTP_AUTHORIZATION']
            ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
            ?? '';
        if (preg_match('/^\s*Bearer\s+(\S+)\s*$/i', $header, $m)) {
            return $m[1];
        }

        $cookieName = (string) Config::get('session.cookie_name', 'lynx_session');
        $cookie = $_COOKIE[$cookieName] ?? '';
        if (is_string($cookie) && $cookie !== '') {
            return $cookie;
        }

        return null;
    }

    /**
     * Device auth token: Authorization Bearer preferred, else X-Device-Token.
     * Does not fall back to session cookie (humans ≠ devices).
     */
    public static function deviceToken(): ?string
    {
        $header = $_SERVER['HTTP_AUTHORIZATION']
            ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
            ?? '';
        if (preg_match('/^\s*Bearer\s+(\S+)\s*$/i', $header, $m)) {
            return $m[1];
        }

        $alt = $_SERVER['HTTP_X_DEVICE_TOKEN'] ?? '';
        if (is_string($alt) && $alt !== '') {
            return $alt;
        }

        return null;
    }

    public static function header(string $name): ?string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        $val = $_SERVER[$key] ?? null;
        return is_string($val) && $val !== '' ? $val : null;
    }

    public static function queryInt(string $name, int $default): int
    {
        if (!isset($_GET[$name]) || $_GET[$name] === '') {
            return $default;
        }
        return (int) $_GET[$name];
    }

    public static function clientIp(): ?string
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;
        return is_string($ip) && $ip !== '' ? substr($ip, 0, 45) : null;
    }

    public static function userAgent(): ?string
    {
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? null;
        return is_string($ua) && $ua !== '' ? substr($ua, 0, 512) : null;
    }
}
