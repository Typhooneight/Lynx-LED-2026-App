<?php
declare(strict_types=1);

namespace Lynx\Auth;

use Lynx\Config;
use Lynx\Database;
use Lynx\Uuid;
use PDO;

final class SessionService
{
    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /** @param array<string, mixed> $user */
    public static function create(array $user): string
    {
        $ttlDays = (int) Config::get('session.ttl_days', 30);
        $now = (int) round(microtime(true) * 1000);
        $expires = $now + ($ttlDays * 86_400_000);
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $pdo = Database::pdo();

        $stmt = $pdo->prepare(
            'INSERT INTO sessions (id, user_id, token_hash, expires_at, created_at, revoked_at)
             VALUES (:id, :user_id, :token_hash, :expires_at, :created_at, NULL)'
        );
        $stmt->execute([
            ':id' => Uuid::v4(),
            ':user_id' => $user['id'],
            ':token_hash' => self::hashToken($token),
            ':expires_at' => $expires,
            ':created_at' => $now,
        ]);

        self::setCookie($token, $expires);

        return $token;
    }

    public static function revoke(?string $token): void
    {
        if ($token === null || $token === '') {
            self::clearCookie();
            return;
        }

        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'UPDATE sessions SET revoked_at = :now
             WHERE token_hash = :token_hash AND revoked_at IS NULL'
        );
        $stmt->execute([
            ':now' => (int) round(microtime(true) * 1000),
            ':token_hash' => self::hashToken($token),
        ]);
        self::clearCookie();
    }

    /**
     * @return array{user: array<string, mixed>, session_id: string}|null
     */
    public static function resolve(?string $token): ?array
    {
        if ($token === null || $token === '') {
            return null;
        }

        $pdo = Database::pdo();
        $now = (int) round(microtime(true) * 1000);
        $stmt = $pdo->prepare(
            'SELECT s.id AS session_id, u.id, u.email, u.display_name, u.role,
                    u.must_change_password, u.is_active, u.created_at, u.last_login_at
             FROM sessions s
             INNER JOIN users u ON u.id = s.user_id
             WHERE s.token_hash = :token_hash
               AND s.revoked_at IS NULL
               AND s.expires_at > :now
             LIMIT 1'
        );
        $stmt->execute([
            ':token_hash' => self::hashToken($token),
            ':now' => $now,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        if (!(int) $row['is_active']) {
            return null;
        }

        $sessionId = (string) $row['session_id'];
        unset($row['session_id'], $row['is_active']);
        $row['must_change_password'] = (bool) (int) $row['must_change_password'];

        return ['user' => $row, 'session_id' => $sessionId];
    }

    private static function setCookie(string $token, int $expiresMs): void
    {
        $name = (string) Config::get('session.cookie_name', 'lynx_session');
        $path = (string) Config::get('session.cookie_path', '/lynxdevices');
        $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (isset($_SERVER['SERVER_PORT']) && (string) $_SERVER['SERVER_PORT'] === '443');

        setcookie($name, $token, [
            'expires' => (int) floor($expiresMs / 1000),
            'path' => $path,
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    private static function clearCookie(): void
    {
        $name = (string) Config::get('session.cookie_name', 'lynx_session');
        $path = (string) Config::get('session.cookie_path', '/lynxdevices');
        setcookie($name, '', [
            'expires' => time() - 3600,
            'path' => $path,
            'secure' => false,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
}
