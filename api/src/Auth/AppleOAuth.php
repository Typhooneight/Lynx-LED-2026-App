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
     * Native iOS Sign in with Apple: verify identity_token (aud = app bundle id)
     * and return a session token + public user (JSON, not SPA redirect).
     *
     * Body: identity_token (required), authorization_code (optional),
     * email / full_name (optional — Apple only sends name on first authorize).
     *
     * @return array{token: string, user: array<string, mixed>}
     */
    public static function nativeLogin(array $body): array
    {
        if (!OAuthService::appleConfigured()) {
            Response::json([
                'error' => 'oauth_not_configured',
                'message' => 'Apple Sign In is not configured. Add oauth.apple.* to config.local.php.',
                'provider' => 'apple',
                'enabled' => false,
            ], 501);
        }

        $idToken = trim((string) ($body['identity_token'] ?? $body['id_token'] ?? ''));
        if ($idToken === '') {
            Response::error('missing_identity_token', 'identity_token is required', 400);
        }

        $claims = self::verifyIdToken($idToken, self::allowedAudiences(true));
        if ($claims === null || empty($claims['sub'])) {
            Response::error(
                'id_token_invalid',
                'Could not verify Apple identity token. Ensure App ID Sign In with Apple is enabled and oauth.apple.ios_bundle_id matches the app bundle id.',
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

        $displayName = self::displayNameFromNativeBody($body);

        try {
            $token = OAuthService::loginOrLink([
                'provider' => 'apple',
                'subject' => (string) $claims['sub'],
                'email' => $email,
                'email_verified' => $emailVerified,
                'display_name' => $displayName,
            ]);
        } catch (\Throwable $e) {
            Response::error('login_failed', 'Could not complete Apple sign-in', 500);
        }

        $resolved = SessionService::resolve($token);
        if ($resolved === null) {
            Response::error('login_failed', 'Session missing after Apple sign-in', 500);
        }

        return [
            'token' => $token,
            'user' => AuthService::publicUser($resolved['user']),
        ];
    }

    /**
     * Audiences Apple may put in id_token aud:
     * - Services ID (web OAuth)
     * - iOS app bundle id(s) for native Sign in with Apple
     *
     * @return list<string>
     */
    public static function allowedAudiences(bool $preferNative = false): array
    {
        $ids = [];
        $web = trim((string) Config::get('oauth.apple.client_id', ''));
        if ($web !== '') {
            $ids[] = $web;
        }

        $ios = trim((string) Config::get('oauth.apple.ios_bundle_id', ''));
        if ($ios === '') {
            $ios = 'com.typhooneight.lynxdevices';
        }
        $ids[] = $ios;

        $extra = Config::get('oauth.apple.native_client_ids', []);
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

        $ids = array_values(array_unique($ids));
        if ($preferNative && $ios !== '') {
            // Put iOS bundle first for clearer logs; verification accepts any.
            $ids = array_values(array_unique(array_merge([$ios], $ids)));
        }
        return $ids;
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function displayNameFromNativeBody(array $body): ?string
    {
        if (isset($body['full_name']) && is_array($body['full_name'])) {
            $parts = array_filter([
                $body['full_name']['givenName'] ?? $body['full_name']['given_name'] ?? null,
                $body['full_name']['familyName'] ?? $body['full_name']['family_name'] ?? null,
            ], static fn ($v) => is_string($v) && trim($v) !== '');
            if ($parts !== []) {
                return trim(implode(' ', $parts));
            }
        }
        if (isset($body['display_name']) && is_string($body['display_name'])) {
            $d = trim($body['display_name']);
            return $d !== '' ? $d : null;
        }
        return null;
    }

    /**
     * Verify Apple id_token via JWKS. Apple currently signs with RS256 (RSA);
     * ES256 is still accepted if keys rotate that way.
     *
     * @param list<string>|null $allowedAudiences null = web Services ID only (legacy callback)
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

        if ($allowedAudiences === null) {
            $allowedAudiences = [(string) Config::get('oauth.apple.client_id')];
        }
        $allowedAudiences = array_values(array_filter(
            $allowedAudiences,
            static fn ($v) => is_string($v) && $v !== ''
        ));

        $iss = (string) ($payload['iss'] ?? '');
        $aud = $payload['aud'] ?? null;
        $exp = (int) ($payload['exp'] ?? 0);
        if ($iss !== 'https://appleid.apple.com') {
            return null;
        }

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
                if (in_array($allowed, $aud, true)) {
                    $audOk = true;
                    break;
                }
            }
        }
        if (!$audOk || $exp < time() - 60) {
            return null;
        }

        return $payload;
    }
}
