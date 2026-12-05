<?php
declare(strict_types=1);

namespace Lynx\Auth;

use Lynx\Config;
use Lynx\Http\HttpClient;
use Lynx\Response;

final class GoogleOAuth
{
    private const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    // Note: /userinfo (no /v1) returns 404 — must use /v1/userinfo.
    private const USERINFO_URL = 'https://openidconnect.googleapis.com/v1/userinfo';
    private const USERINFO_URL_FALLBACK = 'https://www.googleapis.com/oauth2/v3/userinfo';
    private const JWKS_URL = 'https://www.googleapis.com/oauth2/v3/certs';

    public static function start(?string $returnTo = null): void
    {
        if (!OAuthService::googleConfigured()) {
            Response::json([
                'error' => 'oauth_not_configured',
                'message' => 'Google OAuth is not configured. Add oauth.google.client_id and client_secret to config.local.php.',
                'provider' => 'google',
                'enabled' => false,
            ], 501);
        }

        $state = OAuthState::issue('google', $returnTo);
        $params = [
            'client_id' => (string) Config::get('oauth.google.client_id'),
            'redirect_uri' => OAuthService::redirectUri('google'),
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'state' => $state,
            'access_type' => 'online',
            'include_granted_scopes' => 'true',
            'prompt' => 'select_account',
        ];
        OAuthService::redirect(self::AUTH_URL . '?' . http_build_query($params));
    }

    public static function callback(): void
    {
        if (!OAuthService::googleConfigured()) {
            OAuthService::redirect(OAuthService::spaErrorUrl(
                'oauth_not_configured',
                'Google OAuth is not configured'
            ));
        }

        $error = isset($_GET['error']) ? (string) $_GET['error'] : '';
        if ($error !== '') {
            OAuthService::redirect(OAuthService::spaErrorUrl(
                'google_denied',
                $error === 'access_denied' ? 'Google sign-in was cancelled' : $error
            ));
        }

        $code = isset($_GET['code']) ? (string) $_GET['code'] : '';
        $state = isset($_GET['state']) ? (string) $_GET['state'] : '';
        $parsed = OAuthState::consume($state, 'google');
        if ($code === '' || $parsed === null) {
            OAuthService::redirect(OAuthService::spaErrorUrl(
                'invalid_state',
                'Invalid or expired Google OAuth state'
            ));
        }

        $tokenRes = HttpClient::request('POST', self::TOKEN_URL, [], [
            'code' => $code,
            'client_id' => (string) Config::get('oauth.google.client_id'),
            'client_secret' => (string) Config::get('oauth.google.client_secret'),
            'redirect_uri' => OAuthService::redirectUri('google'),
            'grant_type' => 'authorization_code',
        ]);
        $tokenJson = is_array($tokenRes['json']) ? $tokenRes['json'] : null;
        $accessToken = $tokenJson !== null ? (string) ($tokenJson['access_token'] ?? '') : '';
        $idToken = $tokenJson !== null ? (string) ($tokenJson['id_token'] ?? '') : '';
        if ($tokenRes['status'] < 200 || $tokenRes['status'] >= 300 || $accessToken === '') {
            $gErr = $tokenJson !== null ? (string) ($tokenJson['error'] ?? 'token_exchange_failed') : 'token_exchange_failed';
            OAuthService::redirect(OAuthService::spaErrorUrl(
                $gErr !== '' ? $gErr : 'token_exchange_failed',
                'Google token exchange failed'
            ));
        }

        $info = self::fetchUserInfo($accessToken);

        // Fallback: claims from id_token issued in the same token response (openid scope).
        if (($info === null || empty($info['sub'])) && $idToken !== '') {
            $info = self::claimsFromIdToken($idToken);
        }

        if ($info === null || empty($info['sub'])) {
            OAuthService::redirect(OAuthService::spaErrorUrl(
                'userinfo_failed',
                'Could not read Google profile'
            ));
        }

        $email = isset($info['email']) ? (string) $info['email'] : null;
        $verified = !empty($info['email_verified']);
        if (is_string($info['email_verified'] ?? null)) {
            $verified = $info['email_verified'] === 'true';
        }
        $name = isset($info['name']) ? (string) $info['name'] : null;

        try {
            $token = OAuthService::loginOrLink([
                'provider' => 'google',
                'subject' => (string) $info['sub'],
                'email' => $email,
                'email_verified' => $verified,
                'display_name' => $name,
            ]);
        } catch (\Throwable $e) {
            OAuthService::redirect(OAuthService::spaErrorUrl(
                'login_failed',
                'Could not complete Google sign-in'
            ));
        }

        OAuthService::redirect(OAuthService::spaCallbackUrl($token, $parsed['return_to']));
    }

    /** @return array<string, mixed>|null */
    private static function fetchUserInfo(string $accessToken): ?array
    {
        $headers = ['Authorization' => 'Bearer ' . $accessToken];
        foreach ([self::USERINFO_URL, self::USERINFO_URL_FALLBACK] as $url) {
            $infoRes = HttpClient::request('GET', $url, $headers);
            if (is_array($infoRes['json']) && !empty($infoRes['json']['sub'])) {
                return $infoRes['json'];
            }
        }
        return null;
    }

    /**
     * Native iOS Google Sign-In: verify id_token (JWKS) and return session JSON.
     *
     * Body: id_token or identity_token (required), email / display_name optional.
     * With GIDConfiguration.serverClientID set to the web client, aud is usually the
     * web oauth.google.client_id; otherwise aud is oauth.google.ios_client_id.
     *
     * @param array<string, mixed> $body
     * @return array{token: string, user: array<string, mixed>}
     */
    public static function nativeLogin(array $body): array
    {
        if (!OAuthService::googleConfigured()) {
            Response::json([
                'error' => 'oauth_not_configured',
                'message' => 'Google OAuth is not configured. Add oauth.google.client_id and client_secret to config.local.php.',
                'provider' => 'google',
                'enabled' => false,
            ], 501);
        }

        $idToken = trim((string) ($body['id_token'] ?? $body['identity_token'] ?? ''));
        if ($idToken === '') {
            Response::error('missing_id_token', 'id_token is required', 400);
        }

        $claims = self::verifyIdToken($idToken, self::allowedAudiences());
        if ($claims === null || empty($claims['sub'])) {
            Response::error(
                'id_token_invalid',
                'Could not verify Google id_token. Ensure the iOS client uses serverClientID = web client_id (or set oauth.google.ios_client_id to match aud).',
                401
            );
        }

        $email = isset($claims['email']) ? (string) $claims['email'] : null;
        if ($email === null || $email === '') {
            $email = isset($body['email']) ? (string) $body['email'] : null;
        }

        $emailVerified = false;
        if (isset($claims['email_verified'])) {
            $emailVerified = $claims['email_verified'] === true
                || $claims['email_verified'] === 'true'
                || $claims['email_verified'] === 1;
        }

        $displayName = null;
        if (isset($claims['name']) && is_string($claims['name']) && trim($claims['name']) !== '') {
            $displayName = trim((string) $claims['name']);
        } elseif (isset($body['display_name']) && is_string($body['display_name'])) {
            $d = trim($body['display_name']);
            $displayName = $d !== '' ? $d : null;
        }

        try {
            $token = OAuthService::loginOrLink([
                'provider' => 'google',
                'subject' => (string) $claims['sub'],
                'email' => $email,
                'email_verified' => $emailVerified,
                'display_name' => $displayName,
            ]);
        } catch (\Throwable $e) {
            Response::error('login_failed', 'Could not complete Google sign-in', 500);
        }

        $resolved = SessionService::resolve($token);
        if ($resolved === null) {
            Response::error('login_failed', 'Session missing after Google sign-in', 500);
        }

        return [
            'token' => $token,
            'user' => AuthService::publicUser($resolved['user']),
        ];
    }

    /**
     * Audiences Google may put in native id_token aud:
     * - Web OAuth client_id (when GID serverClientID is set — preferred)
     * - iOS OAuth client_id (GID clientID / no serverClientID)
     *
     * @return list<string>
     */
    public static function allowedAudiences(): array
    {
        $ids = [];
        $web = trim((string) Config::get('oauth.google.client_id', ''));
        if ($web !== '') {
            $ids[] = $web;
        }

        $ios = trim((string) Config::get('oauth.google.ios_client_id', ''));
        if ($ios !== '') {
            $ids[] = $ios;
        }

        $extra = Config::get('oauth.google.native_client_ids', []);
        if (is_array($extra)) {
            foreach ($extra as $id) {
                if (is_string($id) && trim($id) !== '') {
                    $ids[] = trim($id);
                }
            }
        } elseif (is_string($extra) && trim($extra) !== '') {
            foreach (explode(',', $extra) as $id) {
                $id = trim($id);
                if ($id !== '') {
                    $ids[] = $id;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Verify Google id_token via JWKS (RS256).
     *
     * @param list<string>|null $allowedAudiences null = web client_id only
     * @return array<string, mixed>|null
     */
    public static function verifyIdToken(string $jwt, ?array $allowedAudiences = null): ?array
    {
        $decoded = Jwt::decodeUnverified($jwt);
        if ($decoded === null) {
            return null;
        }
        $kid = (string) ($decoded['header']['kid'] ?? '');
        $alg = (string) ($decoded['header']['alg'] ?? '');
        if ($kid === '' || $alg !== 'RS256') {
            return null;
        }

        $jwks = HttpClient::request('GET', self::JWKS_URL);
        $keys = is_array($jwks['json']) ? ($jwks['json']['keys'] ?? null) : null;
        if (!is_array($keys)) {
            return null;
        }

        $pem = null;
        foreach ($keys as $jwk) {
            if (!is_array($jwk)) {
                continue;
            }
            if (($jwk['kid'] ?? '') === $kid) {
                $pem = Jwt::jwkToPem($jwk);
                break;
            }
        }
        if ($pem === null) {
            return null;
        }

        $payload = Jwt::verify($jwt, $pem);
        if ($payload === null) {
            return null;
        }

        if ($allowedAudiences === null) {
            $allowedAudiences = [(string) Config::get('oauth.google.client_id')];
        }
        $allowedAudiences = array_values(array_filter(
            $allowedAudiences,
            static fn ($v) => is_string($v) && $v !== ''
        ));
        if ($allowedAudiences === []) {
            return null;
        }

        $iss = (string) ($payload['iss'] ?? '');
        $issOk = $iss === 'https://accounts.google.com' || $iss === 'accounts.google.com';
        $exp = (int) ($payload['exp'] ?? 0);
        if (!$issOk || $exp < time() - 60 || empty($payload['sub'])) {
            return null;
        }

        $aud = $payload['aud'] ?? null;
        $audOk = false;
        if (is_string($aud)) {
            foreach ($allowedAudiences as $allowed) {
                if (hash_equals($allowed, $aud)) {
                    $audOk = true;
                    break;
                }
            }
        } elseif (is_array($aud)) {
            foreach ($allowedAudiences as $allowed) {
                foreach ($aud as $a) {
                    if (is_string($a) && hash_equals($allowed, $a)) {
                        $audOk = true;
                        break 2;
                    }
                }
            }
        }

        return $audOk ? $payload : null;
    }

    /**
     * Use id_token payload from Google's token endpoint (TLS). Not a substitute for
     * full JWKS verify, but safe enough as fallback after a successful code exchange.
     *
     * @return array<string, mixed>|null
     */
    private static function claimsFromIdToken(string $jwt): ?array
    {
        // Prefer full JWKS verify; fall back to unsigned claims check (legacy path).
        $verified = self::verifyIdToken($jwt, self::allowedAudiences());
        if ($verified !== null) {
            return $verified;
        }

        $decoded = Jwt::decodeUnverified($jwt);
        if ($decoded === null) {
            return null;
        }
        $payload = $decoded['payload'];
        $aud = $payload['aud'] ?? null;
        $allowed = self::allowedAudiences();
        $audOk = false;
        if (is_string($aud)) {
            foreach ($allowed as $clientId) {
                if (hash_equals($clientId, $aud)) {
                    $audOk = true;
                    break;
                }
            }
        } elseif (is_array($aud)) {
            foreach ($allowed as $clientId) {
                if (in_array($clientId, $aud, true)) {
                    $audOk = true;
                    break;
                }
            }
        }
        $iss = (string) ($payload['iss'] ?? '');
        $issOk = $iss === 'https://accounts.google.com' || $iss === 'accounts.google.com';
        $exp = (int) ($payload['exp'] ?? 0);
        if (!$audOk || !$issOk || $exp < time() - 60 || empty($payload['sub'])) {
            return null;
        }
        return $payload;
    }
}
