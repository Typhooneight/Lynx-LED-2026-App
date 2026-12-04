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
     * Use id_token payload from Google's token endpoint (TLS). Not a substitute for
     * full JWKS verify, but safe enough as fallback after a successful code exchange.
     *
     * @return array<string, mixed>|null
     */
    private static function claimsFromIdToken(string $jwt): ?array
    {
        $decoded = Jwt::decodeUnverified($jwt);
        if ($decoded === null) {
            return null;
        }
        $payload = $decoded['payload'];
        $aud = $payload['aud'] ?? null;
        $clientId = (string) Config::get('oauth.google.client_id');
        $audOk = is_string($aud)
            ? hash_equals($clientId, $aud)
            : (is_array($aud) && in_array($clientId, $aud, true));
        $iss = (string) ($payload['iss'] ?? '');
        $issOk = $iss === 'https://accounts.google.com' || $iss === 'accounts.google.com';
        $exp = (int) ($payload['exp'] ?? 0);
        if (!$audOk || !$issOk || $exp < time() - 60 || empty($payload['sub'])) {
            return null;
        }
        return $payload;
    }
}
