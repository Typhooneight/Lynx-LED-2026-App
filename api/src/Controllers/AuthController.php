<?php
declare(strict_types=1);

namespace Lynx\Controllers;

use Lynx\Auth\AppleOAuth;
use Lynx\Auth\AuthService;
use Lynx\Auth\BootstrapAdmin;
use Lynx\Auth\GoogleOAuth;
use Lynx\Auth\OAuthService;
use Lynx\Auth\SessionService;
use Lynx\Request;
use Lynx\Response;

/**
 * Local email/password auth + Google / Apple OAuth (gated until configured).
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
            'oauth' => OAuthService::providerStatus(),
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
            'oauth' => OAuthService::providerStatus(),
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
            'oauth' => OAuthService::providerStatus(),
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

    /** Public: which OAuth providers are configured (SPA login buttons). */
    public static function oauthStatus(): void
    {
        Response::json([
            'oauth' => OAuthService::providerStatus(),
        ]);
    }

    public static function oauthGoogle(): void
    {
        $returnTo = isset($_GET['return_to']) ? (string) $_GET['return_to'] : null;
        GoogleOAuth::start($returnTo);
    }

    public static function oauthGoogleCallback(): void
    {
        self::ensureDbReady();
        GoogleOAuth::callback();
    }

    public static function oauthApple(): void
    {
        $returnTo = isset($_GET['return_to']) ? (string) $_GET['return_to'] : null;
        AppleOAuth::start($returnTo);
    }

    public static function oauthAppleCallback(): void
    {
        self::ensureDbReady();
        AppleOAuth::callback();
    }

    /**
     * Native iOS Sign in with Apple — POST identity_token, get session JSON.
     * Distinct from web form_post callback (SPA redirect).
     */
    public static function oauthAppleNative(): void
    {
        self::ensureDbReady();
        BootstrapAdmin::ensure();

        $body = Request::jsonBody();
        $result = AppleOAuth::nativeLogin($body);
        Response::json([
            'token' => $result['token'],
            'user' => $result['user'],
            'oauth' => OAuthService::providerStatus(),
        ]);
    }

    /**
     * Native iOS Google Sign-In — POST id_token, get session JSON.
     * Distinct from web redirect callback (SPA).
     */
    public static function oauthGoogleNative(): void
    {
        self::ensureDbReady();
        BootstrapAdmin::ensure();

        $body = Request::jsonBody();
        $result = GoogleOAuth::nativeLogin($body);
        Response::json([
            'token' => $result['token'],
            'user' => $result['user'],
            'oauth' => OAuthService::providerStatus(),
        ]);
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
