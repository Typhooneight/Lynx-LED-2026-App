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
    private const USERINFO_URL = 'https://openidconnect.googleapis.com/userinfo';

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
        $accessToken = is_array($tokenRes['json']) ? (string) ($tokenRes['json']['access_token'] ?? '') : '';
        if ($tokenRes['status'] < 200 || $tokenRes['status'] >= 300 || $accessToken === '') {
            OAuthService::redirect(OAuthService::spaErrorUrl(
                'token_exchange_failed',
                'Google token exchange failed'
            ));
        }

        $infoRes = HttpClient::request('GET', self::USERINFO_URL, [
            'Authorization' => 'Bearer ' . $accessToken,
        ]);
        $info = $infoRes['json'];
        if (!is_array($info) || empty($info['sub'])) {
            OAuthService::redirect(OAuthService::spaErrorUrl(
                'userinfo_failed',
                'Could not read Google profile'
            ));
        }

        $email = isset($info['email']) ? (string) $info['email'] : null;
        $verified = !empty($info['email_verified']);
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
}
