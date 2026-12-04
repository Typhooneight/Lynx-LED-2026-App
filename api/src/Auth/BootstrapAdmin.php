<?php
declare(strict_types=1);

namespace Lynx\Auth;

use Lynx\Activity;
use Lynx\Config;
use Lynx\Database;
use Lynx\Uuid;
use PDO;

/**
 * Seeds the PDF bootstrap administrator once from config.local.php.
 * Never logs or returns the plaintext password.
 */
final class BootstrapAdmin
{
    public static function ensure(): array
    {
        $pdo = Database::pdo();

        if (self::isSeeded($pdo)) {
            return ['seeded' => true, 'created' => false];
        }

        $email = strtolower(trim((string) Config::get('bootstrap.admin_email', 'admin')));
        $password = (string) Config::get('bootstrap.admin_password', '');
        $displayName = (string) Config::get('bootstrap.admin_display_name', 'Administrator');

        if ($email === '' || $password === '') {
            return [
                'seeded' => false,
                'created' => false,
                'message' => 'Set bootstrap.admin_email and bootstrap.admin_password in config.local.php, then re-run seed.',
            ];
        }

        // Another admin may already exist from a manual insert.
        $existing = $pdo->prepare('SELECT id FROM users WHERE email = :email LIMIT 1');
        $existing->execute([':email' => $email]);
        if ($existing->fetchColumn()) {
            self::markSeeded($pdo);
            return ['seeded' => true, 'created' => false, 'message' => 'Admin email already present; marked seeded.'];
        }

        $now = (int) round(microtime(true) * 1000);
        $id = Uuid::v4();
        $stmt = $pdo->prepare(
            'INSERT INTO users
                (id, email, email_verified_at, display_name, password_hash, role,
                 must_change_password, is_active, created_at, updated_at, last_login_at)
             VALUES
                (:id, :email, NULL, :display_name, :password_hash, :role,
                 1, 1, :created_at, :updated_at, NULL)'
        );
        $stmt->execute([
            ':id' => $id,
            ':email' => $email,
            ':display_name' => $displayName,
            ':password_hash' => PasswordHasher::hash($password),
            ':role' => 'administrator',
            ':created_at' => $now,
            ':updated_at' => $now,
        ]);

        self::markSeeded($pdo);
        Activity::log('admin.bootstrap_seeded', $id, null, [
            'email' => $email,
            'must_change_password' => true,
        ]);

        return ['seeded' => true, 'created' => true, 'admin_id' => $id];
    }

    private static function isSeeded(PDO $pdo): bool
    {
        $stmt = $pdo->prepare('SELECT value_json FROM app_settings WHERE `key` = :key LIMIT 1');
        $stmt->execute([':key' => 'bootstrap.admin_seeded']);
        $raw = $stmt->fetchColumn();
        if ($raw === false) {
            return false;
        }
        $decoded = json_decode((string) $raw, true);
        return $decoded === true || $decoded === 1 || $decoded === 'true';
    }

    private static function markSeeded(PDO $pdo): void
    {
        $now = (int) round(microtime(true) * 1000);
        $stmt = $pdo->prepare(
            'INSERT INTO app_settings (`key`, value_json, updated_at, updated_by)
             VALUES (:key, CAST(:value AS JSON), :updated_at, NULL)
             ON DUPLICATE KEY UPDATE value_json = VALUES(value_json), updated_at = VALUES(updated_at)'
        );
        $stmt->execute([
            ':key' => 'bootstrap.admin_seeded',
            ':value' => 'true',
            ':updated_at' => $now,
        ]);
    }
}
