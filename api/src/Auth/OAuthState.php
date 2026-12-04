<?php
declare(strict_types=1);

namespace Lynx\Auth;

use Lynx\Config;

/**
 * Signed OAuth CSRF state (no PHP session store required on Ace Host).
 */
final class OAuthState
{
    private const TTL_SEC = 600;

    public static function issue(string $provider, ?string $returnTo = null): string
    {
        $payload = [
            'p' => $provider,
            'n' => bin2hex(random_bytes(16)),
            'exp' => time() + self::TTL_SEC,
            'r' => self::sanitizeReturnTo($returnTo),
        ];
        $body = Jwt::base64UrlEncode((string) json_encode($payload, JSON_UNESCAPED_SLASHES));
        $sig = hash_hmac('sha256', $body, self::secret(), true);
        return $body . '.' . Jwt::base64UrlEncode($sig);
    }

    /**
     * @return array{provider: string, return_to: string|null}|null
     */
    public static function consume(string $state, string $expectedProvider): ?array
    {
        $parts = explode('.', $state, 2);
        if (count($parts) !== 2) {
            return null;
        }
        [$body, $sigB64] = $parts;
        $sig = Jwt::base64UrlDecode($sigB64);
        $expected = hash_hmac('sha256', $body, self::secret(), true);
        if ($sig === false || !hash_equals($expected, $sig)) {
            return null;
        }
        $json = Jwt::base64UrlDecode($body);
        if ($json === false) {
            return null;
        }
        $payload = json_decode($json, true);
        if (!is_array($payload)) {
            return null;
        }
        if (($payload['p'] ?? '') !== $expectedProvider) {
            return null;
        }
        if (!isset($payload['exp']) || (int) $payload['exp'] < time()) {
            return null;
        }
        $returnTo = isset($payload['r']) && is_string($payload['r']) ? $payload['r'] : null;
        return [
            'provider' => (string) $payload['p'],
            'return_to' => self::sanitizeReturnTo($returnTo),
        ];
    }

    private static function secret(): string
    {
        $configured = (string) Config::get('oauth.state_secret', '');
        if ($configured !== '') {
            return $configured;
        }
        // Derive a stable secret from app material when not explicitly set.
        $parts = [
            (string) Config::get('app_base', ''),
            (string) Config::get('db.pass', ''),
            (string) Config::get('oauth.google.client_secret', ''),
            (string) Config::get('oauth.apple.team_id', ''),
            'lynx-oauth-state-v1',
        ];
        return hash('sha256', implode('|', $parts), true);
    }

    private static function sanitizeReturnTo(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }
        // Relative SPA path only — no open redirects.
        if (!str_starts_with($path, '/') || str_starts_with($path, '//')) {
            return null;
        }
        if (str_contains($path, '://') || str_contains($path, "\n") || str_contains($path, "\r")) {
            return null;
        }
        return substr($path, 0, 200);
    }
}
