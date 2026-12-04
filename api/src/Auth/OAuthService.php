<?php
declare(strict_types=1);

namespace Lynx\Auth;

use Lynx\Activity;
use Lynx\Config;
use Lynx\Database;
use Lynx\Response;
use Lynx\Uuid;
use PDO;

/**
 * Google / Apple OAuth account linking against users + user_oauth_accounts.
 */
final class OAuthService
{
    /** @return array{google: array{enabled: bool, url: string}, apple: array{enabled: bool, url: string}} */
    public static function providerStatus(): array
    {
        return [
            'google' => [
                'enabled' => self::googleConfigured(),
                'url' => '/api/auth/oauth/google',
            ],
            'apple' => [
                'enabled' => self::appleConfigured(),
                'url' => '/api/auth/oauth/apple',
            ],
        ];
    }

    public static function googleConfigured(): bool
    {
        if (!(bool) Config::get('oauth.google.enabled', true)) {
            return false;
        }
        $id = trim((string) Config::get('oauth.google.client_id', ''));
        $secret = trim((string) Config::get('oauth.google.client_secret', ''));
        return $id !== '' && $secret !== ''
            && $id !== 'REPLACE_ME'
            && $secret !== 'REPLACE_ME';
    }

    public static function appleConfigured(): bool
    {
        if (!(bool) Config::get('oauth.apple.enabled', true)) {
            return false;
        }
        $clientId = trim((string) Config::get('oauth.apple.client_id', ''));
        $teamId = trim((string) Config::get('oauth.apple.team_id', ''));
        $keyId = trim((string) Config::get('oauth.apple.key_id', ''));
        $key = self::applePrivateKeyPem();
        return $clientId !== '' && $teamId !== '' && $keyId !== '' && $key !== null
            && $clientId !== 'REPLACE_ME'
            && $teamId !== 'REPLACE_ME'
            && $keyId !== 'REPLACE_ME';
    }

    public static function applePrivateKeyPem(): ?string
    {
        $inline = trim((string) Config::get('oauth.apple.private_key', ''));
        if ($inline !== '' && $inline !== 'REPLACE_ME') {
            // Allow escaped newlines from single-line config.
            $pem = str_replace(['\\n', "\r\n"], ["\n", "\n"], $inline);
            if (str_contains($pem, 'BEGIN PRIVATE KEY') || str_contains($pem, 'BEGIN EC PRIVATE KEY')) {
                return $pem;
            }
        }

        $path = trim((string) Config::get('oauth.apple.private_key_path', ''));
        if ($path === '' || $path === 'REPLACE_ME') {
            return null;
        }
        if (!str_starts_with($path, '/')) {
            $path = LYNX_ROOT . '/' . ltrim($path, '/');
        }
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }
        $pem = file_get_contents($path);
        return is_string($pem) && $pem !== '' ? $pem : null;
    }

    public static function redirectUri(string $provider): string
    {
        $key = 'oauth.' . $provider . '.redirect_uri';
        $configured = trim((string) Config::get($key, ''));
        if ($configured !== '') {
            return $configured;
        }
        $base = rtrim((string) Config::get('app_base', ''), '/');
        return $base . '/api/auth/oauth/' . $provider . '/callback';
    }

    public static function spaCallbackUrl(string $token, ?string $returnTo = null): string
    {
        $base = rtrim((string) Config::get('app_base', ''), '/');
        $path = $returnTo !== null && $returnTo !== '' ? $returnTo : '/';
        $q = http_build_query([
            'token' => $token,
            'next' => $path,
        ]);
        return $base . '/oauth/callback?' . $q;
    }

    public static function spaErrorUrl(string $code, string $message): string
    {
        $base = rtrim((string) Config::get('app_base', ''), '/');
        return $base . '/login?' . http_build_query([
            'oauth_error' => $code,
            'oauth_message' => $message,
        ]);
    }

    public static function redirect(string $url): never
    {
        header('Location: ' . $url, true, 302);
        exit;
    }

    /**
     * Find or create user and link OAuth subject; return session token.
     *
     * @param array{provider: string, subject: string, email: ?string, email_verified: bool, display_name: ?string} $identity
     */
    public static function loginOrLink(array $identity): string
    {
        $provider = $identity['provider'];
        $subject = $identity['subject'];
        if ($provider === '' || $subject === '') {
            Response::error('oauth_identity_missing', 'Provider subject missing', 400);
        }

        $pdo = Database::pdo();
        $now = (int) round(microtime(true) * 1000);

        $linked = $pdo->prepare(
            'SELECT u.id, u.email, u.display_name, u.role, u.must_change_password,
                    u.is_active, u.created_at, u.last_login_at
             FROM user_oauth_accounts o
             INNER JOIN users u ON u.id = o.user_id
             WHERE o.provider = :provider AND o.provider_subject = :subject
             LIMIT 1'
        );
        $linked->execute([
            ':provider' => $provider,
            ':subject' => $subject,
        ]);
        $user = $linked->fetch(PDO::FETCH_ASSOC);

        if ($user === false) {
            $email = self::normalizeOAuthEmail($identity['email'] ?? null);
            if ($email !== null) {
                $byEmail = $pdo->prepare(
                    'SELECT id, email, display_name, role, must_change_password,
                            is_active, created_at, last_login_at
                     FROM users WHERE email = :email LIMIT 1'
                );
                $byEmail->execute([':email' => $email]);
                $user = $byEmail->fetch(PDO::FETCH_ASSOC);
                if ($user !== false) {
                    self::attachOAuth((string) $user['id'], $provider, $subject, $now);
                    if (!empty($identity['email_verified']) && $email !== null) {
                        self::markEmailVerified((string) $user['id'], $now);
                    }
                    Activity::log('user.oauth_linked', (string) $user['id'], null, [
                        'provider' => $provider,
                        'via' => 'email_match',
                    ]);
                }
            }

            if ($user === false) {
                // New OAuth-only account. Email is required by schema UNIQUE NOT NULL.
                if ($email === null) {
                    // Apple may omit email on subsequent sign-ins; synthesize a stable placeholder.
                    $email = $provider . '_' . substr(hash('sha256', $subject), 0, 24) . '@oauth.lynx-led.local';
                }
                if (strcasecmp($email, 'admin') === 0) {
                    Response::error('oauth_reserved', 'This identity cannot be used', 400);
                }

                $id = Uuid::v4();
                $display = $identity['display_name'] ?? null;
                if (is_string($display)) {
                    $display = trim($display);
                    if ($display === '') {
                        $display = null;
                    }
                } else {
                    $display = null;
                }

                $ins = $pdo->prepare(
                    'INSERT INTO users
                        (id, email, email_verified_at, display_name, password_hash, role,
                         must_change_password, is_active, created_at, updated_at, last_login_at)
                     VALUES
                        (:id, :email, :email_verified_at, :display_name, NULL, :role,
                         0, 1, :created_at, :updated_at, :last_login_at)'
                );
                $verifiedAt = !empty($identity['email_verified']) ? $now : null;
                // Synthetic local emails are not verified.
                if (str_ends_with($email, '@oauth.lynx-led.local')) {
                    $verifiedAt = null;
                }
                try {
                    $ins->execute([
                        ':id' => $id,
                        ':email' => $email,
                        ':email_verified_at' => $verifiedAt,
                        ':display_name' => $display,
                        ':role' => 'standard',
                        ':created_at' => $now,
                        ':updated_at' => $now,
                        ':last_login_at' => $now,
                    ]);
                } catch (\PDOException $e) {
                    // Race: email taken between select and insert — re-fetch and link.
                    if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                        $byEmail = $pdo->prepare(
                            'SELECT id, email, display_name, role, must_change_password,
                                    is_active, created_at, last_login_at
                             FROM users WHERE email = :email LIMIT 1'
                        );
                        $byEmail->execute([':email' => $email]);
                        $user = $byEmail->fetch(PDO::FETCH_ASSOC);
                        if ($user === false) {
                            throw $e;
                        }
                        self::attachOAuth((string) $user['id'], $provider, $subject, $now);
                        Activity::log('user.oauth_linked', (string) $user['id'], null, [
                            'provider' => $provider,
                            'via' => 'email_race',
                        ]);
                    } else {
                        throw $e;
                    }
                }

                if ($user === false) {
                    self::attachOAuth($id, $provider, $subject, $now);
                    Activity::log('user.oauth_registered', $id, null, [
                        'provider' => $provider,
                        'email' => $email,
                    ]);
                    $user = [
                        'id' => $id,
                        'email' => $email,
                        'display_name' => $display,
                        'role' => 'standard',
                        'must_change_password' => false,
                        'is_active' => 1,
                        'created_at' => $now,
                        'last_login_at' => $now,
                    ];
                }
            }
        }

        if (!(int) ($user['is_active'] ?? 1)) {
            Response::error('account_disabled', 'Account is disabled', 403);
        }

        $touch = $pdo->prepare(
            'UPDATE users SET last_login_at = :last_login_at, updated_at = :updated_at WHERE id = :id'
        );
        $touch->execute([
            ':last_login_at' => $now,
            ':updated_at' => $now,
            ':id' => $user['id'],
        ]);
        $user['last_login_at'] = $now;
        $user['must_change_password'] = (bool) (int) ($user['must_change_password'] ?? 0);
        unset($user['is_active']);

        Activity::log('user.oauth_login', (string) $user['id'], null, ['provider' => $provider]);
        return SessionService::create($user);
    }

    private static function attachOAuth(string $userId, string $provider, string $subject, int $now): void
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'INSERT INTO user_oauth_accounts (id, user_id, provider, provider_subject, created_at)
             VALUES (:id, :user_id, :provider, :subject, :created_at)'
        );
        try {
            $stmt->execute([
                ':id' => Uuid::v4(),
                ':user_id' => $userId,
                ':provider' => $provider,
                ':subject' => $subject,
                ':created_at' => $now,
            ]);
        } catch (\PDOException $e) {
            // Unique provider+subject already linked (parallel callback) — OK if same user.
            if ((int) ($e->errorInfo[1] ?? 0) !== 1062) {
                throw $e;
            }
        }
    }

    private static function markEmailVerified(string $userId, int $now): void
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'UPDATE users
             SET email_verified_at = COALESCE(email_verified_at, :verified_at), updated_at = :updated_at
             WHERE id = :id'
        );
        $stmt->execute([
            ':verified_at' => $now,
            ':updated_at' => $now,
            ':id' => $userId,
        ]);
    }

    private static function normalizeOAuthEmail(?string $email): ?string
    {
        if ($email === null) {
            return null;
        }
        $email = AuthService::normalizeEmail($email);
        if ($email === '' || !AuthService::isValidEmail($email)) {
            return null;
        }
        return $email;
    }
}
