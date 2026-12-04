<?php
declare(strict_types=1);

namespace Lynx\Auth;

use Lynx\Activity;
use Lynx\Database;
use Lynx\Request;
use Lynx\Response;
use Lynx\Uuid;
use PDO;

final class AuthService
{
    private const MIN_PASSWORD_LEN = 8;

    /** @return array<string, mixed> */
    public static function publicUser(array $user): array
    {
        return [
            'id' => $user['id'],
            'email' => $user['email'],
            'display_name' => $user['display_name'],
            'role' => $user['role'],
            'must_change_password' => (bool) $user['must_change_password'],
            'created_at' => isset($user['created_at']) ? (int) $user['created_at'] : null,
            'last_login_at' => isset($user['last_login_at']) && $user['last_login_at'] !== null
                ? (int) $user['last_login_at']
                : null,
        ];
    }

    /**
     * Require a valid session. Optionally require roles and/or that password
     * has been changed (admin mutations).
     *
     * @param list<string>|null $roles
     * @return array{user: array<string, mixed>, session_id: string, token: string}
     */
    public static function requireUser(?array $roles = null, bool $allowMustChange = false): array
    {
        $token = Request::bearerToken();
        $resolved = SessionService::resolve($token);
        if ($resolved === null) {
            Response::error('unauthenticated', 'Authentication required', 401);
        }

        $user = $resolved['user'];
        if (!$allowMustChange && !empty($user['must_change_password'])) {
            Response::error(
                'password_change_required',
                'Password change required before continuing',
                403
            );
        }

        if ($roles !== null && !in_array($user['role'], $roles, true)) {
            Response::error('forbidden', 'Insufficient role', 403);
        }

        return [
            'user' => $user,
            'session_id' => $resolved['session_id'],
            'token' => (string) $token,
        ];
    }

    /** @return array{user: array<string, mixed>, token: string} */
    public static function register(string $email, string $password, ?string $displayName): array
    {
        $email = self::normalizeEmail($email);
        self::assertPassword($password);
        if ($email === '' || !self::isValidEmail($email)) {
            Response::error('invalid_email', 'A valid email is required', 400);
        }

        // Reserve bootstrap admin login identifier.
        if (strcasecmp($email, 'admin') === 0) {
            Response::error('invalid_email', 'This login is reserved', 400);
        }

        $pdo = Database::pdo();
        $check = $pdo->prepare('SELECT id FROM users WHERE email = :email LIMIT 1');
        $check->execute([':email' => $email]);
        if ($check->fetchColumn()) {
            Response::error('email_taken', 'Email already registered', 409);
        }

        $now = (int) round(microtime(true) * 1000);
        $id = Uuid::v4();
        $stmt = $pdo->prepare(
            'INSERT INTO users
                (id, email, email_verified_at, display_name, password_hash, role,
                 must_change_password, is_active, created_at, updated_at, last_login_at)
             VALUES
                (:id, :email, NULL, :display_name, :password_hash, :role,
                 0, 1, :created_at, :updated_at, :last_login_at)'
        );
        $stmt->execute([
            ':id' => $id,
            ':email' => $email,
            ':display_name' => $displayName !== null && trim($displayName) !== ''
                ? trim($displayName)
                : null,
            ':password_hash' => PasswordHasher::hash($password),
            ':role' => 'standard',
            ':created_at' => $now,
            ':updated_at' => $now,
            ':last_login_at' => $now,
        ]);

        $user = self::findById($id);
        if ($user === null) {
            Response::error('server_error', 'User create failed', 500);
        }

        Activity::log('user.registered', $id, null, ['email' => $email]);
        $token = SessionService::create($user);

        return ['user' => $user, 'token' => $token];
    }

    /**
     * Local sign-in. `$login` is an email address OR a username/identifier
     * stored in users.email (bootstrap admin uses `admin`, not an email).
     *
     * @return array{user: array<string, mixed>, token: string}
     */
    public static function login(string $login, string $password): array
    {
        $login = self::normalizeLogin($login);
        if ($login === '' || $password === '') {
            Response::error(
                'invalid_credentials',
                'Email or username and password are required',
                400
            );
        }
        if (!self::isValidLoginIdentifier($login)) {
            Response::error(
                'invalid_credentials',
                'Invalid email/username or password',
                401
            );
        }

        // Explicitly allow non-email identifiers (e.g. bootstrap `admin`).
        // Do not require FILTER_VALIDATE_EMAIL for login.

        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT id, email, display_name, password_hash, role, must_change_password,
                    is_active, created_at, last_login_at
             FROM users WHERE email = :login LIMIT 1'
        );
        $stmt->execute([':login' => $login]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row === false || empty($row['password_hash'])) {
            Response::error('invalid_credentials', 'Invalid email/username or password', 401);
        }
        if (!(int) $row['is_active']) {
            Response::error('account_disabled', 'Account is disabled', 403);
        }
        if (!PasswordHasher::verify($password, (string) $row['password_hash'])) {
            Response::error('invalid_credentials', 'Invalid email or password', 401);
        }

        if (PasswordHasher::needsRehash((string) $row['password_hash'])) {
            $upd = $pdo->prepare(
                'UPDATE users SET password_hash = :hash, updated_at = :updated_at WHERE id = :id'
            );
            $upd->execute([
                ':hash' => PasswordHasher::hash($password),
                ':updated_at' => (int) round(microtime(true) * 1000),
                ':id' => $row['id'],
            ]);
        }

        $now = (int) round(microtime(true) * 1000);
        $touch = $pdo->prepare(
            'UPDATE users SET last_login_at = :last_login_at, updated_at = :updated_at WHERE id = :id'
        );
        $touch->execute([
            ':last_login_at' => $now,
            ':updated_at' => $now,
            ':id' => $row['id'],
        ]);

        $row['must_change_password'] = (bool) (int) $row['must_change_password'];
        $row['last_login_at'] = $now;
        unset($row['password_hash'], $row['is_active']);

        Activity::log('user.login', $row['id'], null, ['email' => $row['email']]);
        $token = SessionService::create($row);

        return ['user' => $row, 'token' => $token];
    }

    /** @param array<string, mixed> $user */
    public static function changePassword(array $user, string $currentPassword, string $newPassword): void
    {
        self::assertPassword($newPassword);

        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $user['id']]);
        $hash = $stmt->fetchColumn();
        if ($hash === false || !PasswordHasher::verify($currentPassword, (string) $hash)) {
            Response::error('invalid_credentials', 'Current password is incorrect', 401);
        }

        if ($currentPassword === $newPassword) {
            Response::error('same_password', 'New password must be different', 400);
        }

        // Bootstrap seed must not remain after forced change.
        $bootstrapPassword = (string) \Lynx\Config::get('bootstrap.admin_password', '');
        if ($bootstrapPassword !== '' && hash_equals($bootstrapPassword, $newPassword)) {
            Response::error(
                'weak_password',
                'Choose a new password that is not the bootstrap default',
                400
            );
        }

        $now = (int) round(microtime(true) * 1000);
        $upd = $pdo->prepare(
            'UPDATE users
             SET password_hash = :hash, must_change_password = 0, updated_at = :updated_at
             WHERE id = :id'
        );
        $upd->execute([
            ':hash' => PasswordHasher::hash($newPassword),
            ':updated_at' => $now,
            ':id' => $user['id'],
        ]);

        Activity::log('admin.password_changed', $user['id'], null, [
            'forced' => !empty($user['must_change_password']),
        ]);
    }

    /** @return array<string, mixed>|null */
    public static function findById(string $id): ?array
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT id, email, display_name, role, must_change_password, created_at, last_login_at
             FROM users WHERE id = :id LIMIT 1'
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $row['must_change_password'] = (bool) (int) $row['must_change_password'];
        return $row;
    }

    public static function normalizeEmail(string $email): string
    {
        return self::normalizeLogin($email);
    }

    /** Normalize login identifier (email or username such as bootstrap `admin`). */
    public static function normalizeLogin(string $login): string
    {
        return strtolower(trim($login));
    }

    public static function isValidEmail(string $email): bool
    {
        // Register requires a real email. Login accepts usernames too (see login()).
        return (bool) filter_var($email, FILTER_VALIDATE_EMAIL);
    }

    public static function isValidLoginIdentifier(string $login): bool
    {
        if ($login === '') {
            return false;
        }
        // Username: letters, digits, . _ - @ (covers emails + bootstrap `admin`)
        return (bool) preg_match('/^[a-z0-9._@+-]{1,255}$/i', $login);
    }

    private static function assertPassword(string $password): void
    {
        if (strlen($password) < self::MIN_PASSWORD_LEN) {
            Response::error(
                'weak_password',
                'Password must be at least ' . self::MIN_PASSWORD_LEN . ' characters',
                400
            );
        }
    }
}
