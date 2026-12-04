<?php
declare(strict_types=1);

namespace Lynx\Auth;

use Lynx\Config;
use Lynx\Http\HttpClient;
use Lynx\Response;

final class AppleOAuth
{
    private const AUTH_URL = 'https://appleid.apple.com/auth/authorize';
    private const TOKEN_URL = 'https://appleid.apple.com/auth/token';
    private const JWKS_URL = 'https://appleid.apple.com/auth/keys';

    public static function start(?string $returnTo = null): void
    {
        if (!OAuthService::appleConfigured()) {
            Response::json([
                'error' => 'oauth_not_configured',
                'message' => 'Apple Sign In is not configured. Add oauth.apple.* to config.local.php (Services ID, Team ID, Key ID, .p8).',
                'provider' => 'apple',
                'enabled' => false,
            ], 501);
        }

        $state = OAuthState::issue('apple', $returnTo);
        $params = [
            'client_id' => (string) Config::get('oauth.apple.client_id'),
            'redirect_uri' => OAuthService::redirectUri('apple'),
            'response_type' => 'code id_token',
            'response_mode' => 'form_post',
            'scope' => 'name email',
            'state' => $state,
        ];
        OAuthService::redirect(self::AUTH_URL . '?' . http_build_query($params));
    }

    public static function callback(): void
    {
        if (!OAuthService::appleConfigured()) {
            OAuthService::redirect(OAuthService::spaErrorUrl(
                'oauth_not_configured',
                'Apple Sign In is not configured'
            ));
        }

        // Apple uses form_post (POST body). Also accept query for local tests.
        $error = (string) ($_POST['error'] ?? $_GET['error'] ?? '');
        if ($error !== '') {
            OAuthService::redirect(OAuthService::spaErrorUrl(
                'apple_denied',
                $error === 'user_cancelled_authorize' || $error === 'access_denied'
                    ? 'Apple sign-in was cancelled'
                    : $error
            ));
        }

        $code = (string) ($_POST['code'] ?? $_GET['code'] ?? '');
        $idToken = (string) ($_POST['id_token'] ?? $_GET['id_token'] ?? '');
        $state = (string) ($_POST['state'] ?? $_GET['state'] ?? '');
        $userJson = (string) ($_POST['user'] ?? '');

        $parsed = OAuthState::consume($state, 'apple');
        if ($parsed === null || ($code === '' && $idToken === '')) {
            OAuthService::redirect(OAuthService::spaErrorUrl(
                'invalid_state',
                'Invalid or expired Apple OAuth state'
            ));
        }

        $claims = null;
        if ($idToken !== '') {
            $claims = self::verifyIdToken($idToken);
        }

        // Prefer token endpoint when we have a code (fresh tokens + rotates client_secret).
        if ($code !== '') {
            $clientSecret = self::clientSecretJwt();
            $tokenRes = HttpClient::request('POST', self::TOKEN_URL, [], [
                'client_id' => (string) Config::get('oauth.apple.client_id'),
                'client_secret' => $clientSecret,
                'code' => $code,
                'grant_type' => 'authorization_code',
                'redirect_uri' => OAuthService::redirectUri('apple'),
            ]);
            if ($tokenRes['status'] >= 200 && $tokenRes['status'] < 300 && is_array($tokenRes['json'])) {
                $fromToken = (string) ($tokenRes['json']['id_token'] ?? '');
                if ($fromToken !== '') {
                    $verified = self::verifyIdToken($fromToken);
                    if ($verified !== null) {
                        $claims = $verified;
                    }
                }
            } elseif ($claims === null) {
                $appleErr = is_array($tokenRes['json'])
                    ? (string) ($tokenRes['json']['error'] ?? 'token_exchange_failed')
                    : 'token_exchange_failed';
                // Surface Apple's error code (e.g. invalid_client) without secrets.
                OAuthService::redirect(OAuthService::spaErrorUrl(
                    $appleErr !== '' ? $appleErr : 'token_exchange_failed',
                    'Apple token exchange failed (' . $appleErr . '). Check Services ID, Team ID, Key ID, and .p8 linkage.'
                ));
            }
        }

        if ($claims === null || empty($claims['sub'])) {
            OAuthService::redirect(OAuthService::spaErrorUrl(
                'id_token_invalid',
                'Could not verify Apple identity token (JWKS/signature). Retry sign-in; if it persists, contact support.'
            ));
        }

        $email = isset($claims['email']) ? (string) $claims['email'] : null;
        $emailVerified = false;
        if (isset($claims['email_verified'])) {
            $emailVerified = $claims['email_verified'] === true
                || $claims['email_verified'] === 'true'
                || $claims['email_verified'] === 1;
        }

        $displayName = null;
        if ($userJson !== '') {
            $userObj = json_decode($userJson, true);
            if (is_array($userObj) && isset($userObj['name']) && is_array($userObj['name'])) {
                $parts = array_filter([
                    $userObj['name']['firstName'] ?? null,
                    $userObj['name']['lastName'] ?? null,
                ], static fn ($v) => is_string($v) && trim($v) !== '');
                if ($parts !== []) {
                    $displayName = trim(implode(' ', $parts));
                }
            }
        }

        try {
            $token = OAuthService::loginOrLink([
                'provider' => 'apple',
                'subject' => (string) $claims['sub'],
                'email' => $email,
                'email_verified' => $emailVerified,
                'display_name' => $displayName,
            ]);
        } catch (\Throwable) {
            OAuthService::redirect(OAuthService::spaErrorUrl(
                'login_failed',
                'Could not complete Apple sign-in'
            ));
        }

        OAuthService::redirect(OAuthService::spaCallbackUrl($token, $parsed['return_to']));
    }

    public static function clientSecretJwt(): string
    {
        $teamId = (string) Config::get('oauth.apple.team_id');
        $clientId = (string) Config::get('oauth.apple.client_id');
        $keyId = (string) Config::get('oauth.apple.key_id');
        $pem = OAuthService::applePrivateKeyPem();
        if ($pem === null) {
            throw new \RuntimeException('Apple private key missing');
        }

        $now = time();
        return Jwt::signEs256(
            ['kid' => $keyId, 'alg' => 'ES256'],
            [
                'iss' => $teamId,
                'iat' => $now,
                'exp' => $now + 15777000, // ≤ 6 months
                'aud' => 'https://appleid.apple.com',
                'sub' => $clientId,
            ],
            $pem
        );
    }

    /**
     * Verify Apple id_token via JWKS. Apple currently signs with RS256 (RSA);
     * ES256 is still accepted if keys rotate that way.
     *
     * @return array<string, mixed>|null
     */
    private static function verifyIdToken(string $jwt): ?array
    {
        $decoded = Jwt::decodeUnverified($jwt);
        if ($decoded === null) {
            return null;
        }
        $kid = (string) ($decoded['header']['kid'] ?? '');
        $alg = (string) ($decoded['header']['alg'] ?? '');
        if ($kid === '' || !in_array($alg, ['RS256', 'ES256'], true)) {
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

        $clientId = (string) Config::get('oauth.apple.client_id');
        $iss = (string) ($payload['iss'] ?? '');
        $aud = $payload['aud'] ?? null;
        $exp = (int) ($payload['exp'] ?? 0);
        if ($iss !== 'https://appleid.apple.com') {
            return null;
        }
        $audOk = is_string($aud)
            ? hash_equals($clientId, $aud)
            : (is_array($aud) && in_array($clientId, $aud, true));
        if (!$audOk || $exp < time() - 60) {
            return null;
        }

        return $payload;
    }
}
