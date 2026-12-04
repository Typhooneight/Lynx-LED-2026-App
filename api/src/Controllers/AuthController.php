<?php
declare(strict_types=1);

namespace Lynx\Controllers;

use Lynx\Auth\AuthService;
use Lynx\Auth\BootstrapAdmin;
use Lynx\Auth\SessionService;
use Lynx\Request;
use Lynx\Response;

/**
 * Local email/password auth + bootstrap admin seed.
 * Google / Apple OAuth are deferred stubs.
 */
final class AuthController
{
    public static function register(): void
    {
        self::ensureDbReady();
        BootstrapAdmin::ensure();

        $body = Request::jsonBody();
        $email = isset($body['email']) ? (string) $body['email'] : '';
        $password = isset($body['password']) ? (string) $body['password'] : '';
        $displayName = isset($body['display_name']) ? (string) $body['display_name'] : null;

        $result = AuthService::register($email, $password, $displayName);
        Response::json([
            'token' => $result['token'],
            'user' => AuthService::publicUser($result['user']),
            'oauth' => self::oauthHooks(),
        ], 201);
    }

    public static function login(): void
    {
        self::ensureDbReady();
        BootstrapAdmin::ensure();

        $body = Request::jsonBody();
        // Accept email OR username/identifier (bootstrap admin is `admin`, not an email).
        $login = '';
        foreach (['login', 'username', 'email'] as $key) {
            if (isset($body[$key]) && is_string($body[$key]) && trim($body[$key]) !== '') {
                $login = (string) $body[$key];
                break;
            }
        }
        $password = isset($body['password']) ? (string) $body['password'] : '';

        $result = AuthService::login($login, $password);
        Response::json([
            'token' => $result['token'],
            'user' => AuthService::publicUser($result['user']),
            'oauth' => self::oauthHooks(),
        ]);
    }

    public static function logout(): void
    {
        $token = Request::bearerToken();
        try {
            SessionService::revoke($token);
        } catch (\Throwable) {
            // Still clear client cookie / return ok if DB briefly unavailable.
            SessionService::revoke(null);
        }
        Response::json(['ok' => true]);
    }

    public static function me(): void
    {
        self::ensureDbReady();
        BootstrapAdmin::ensure();

        $auth = AuthService::requireUser(null, true);
        Response::json([
            'user' => AuthService::publicUser($auth['user']),
            'oauth' => self::oauthHooks(),
        ]);
    }

    public static function changePassword(): void
    {
        self::ensureDbReady();
        $auth = AuthService::requireUser(null, true);

        $body = Request::jsonBody();
        $current = isset($body['current_password']) ? (string) $body['current_password'] : '';
        $new = isset($body['new_password']) ? (string) $body['new_password'] : '';

        AuthService::changePassword($auth['user'], $current, $new);
        $fresh = AuthService::findById($auth['user']['id']);
        if ($fresh === null) {
            Response::error('server_error', 'User missing after password change', 500);
        }

        Response::json([
            'ok' => true,
            'user' => AuthService::publicUser($fresh),
        ]);
    }

    /** One-time seed status / trigger (no password echoed). */
    public static function bootstrapStatus(): void
    {
        self::ensureDbReady();
        $result = BootstrapAdmin::ensure();
        Response::json([
            'ok' => true,
            'bootstrap' => [
                'seeded' => (bool) ($result['seeded'] ?? false),
                'created' => (bool) ($result['created'] ?? false),
                'message' => $result['message'] ?? null,
            ],
        ]);
    }

    public static function oauthGoogle(): void
    {
        Response::json([
            'error' => 'not_implemented',
            'message' => 'Google OAuth deferred — local email/password auth is active',
            'provider' => 'google',
            'hook' => '/api/auth/oauth/google',
        ], 501);
    }

    public static function oauthApple(): void
    {
        Response::json([
            'error' => 'not_implemented',
            'message' => 'Apple Sign In deferred — local email/password auth is active',
            'provider' => 'apple',
            'hook' => '/api/auth/oauth/apple',
        ], 501);
    }

    /** @return array{google: string, apple: string, status: string} */
    private static function oauthHooks(): array
    {
        return [
            'google' => '/api/auth/oauth/google',
            'apple' => '/api/auth/oauth/apple',
            'status' => 'deferred',
        ];
    }

    private static function ensureDbReady(): void
    {
        try {
            \Lynx\Database::pdo();
        } catch (\Throwable) {
            Response::error('db_unavailable', 'Database is not configured or unreachable', 503);
        }
    }
}
