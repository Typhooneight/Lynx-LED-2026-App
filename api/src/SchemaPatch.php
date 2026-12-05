<?php
declare(strict_types=1);

namespace Lynx;

use PDO;

/**
 * Lightweight one-shot schema patches for Ace Host (no shell migrate).
 */
final class SchemaPatch
{
    private static bool $displayNameReady = false;
    private static bool $homeLocationsReady = false;

    /** Ensure devices.display_name exists (Settings rename). */
    public static function ensureDeviceDisplayName(): void
    {
        if (self::$displayNameReady) {
            return;
        }

        $pdo = Database::pdo();
        $stmt = $pdo->query("SHOW COLUMNS FROM devices LIKE 'display_name'");
        $row = $stmt !== false ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
        if ($row === false) {
            $pdo->exec(
                'ALTER TABLE devices ADD COLUMN display_name VARCHAR(128) NULL AFTER serial'
            );
        }
        self::$displayNameReady = true;
    }

    /** Ensure user_homes, home_locations, and devices.location_id exist. */
    public static function ensureHomeLocations(): void
    {
        if (self::$homeLocationsReady) {
            return;
        }

        $pdo = Database::pdo();

        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS user_homes (
              user_id    CHAR(36)     NOT NULL,
              name       VARCHAR(128) NOT NULL DEFAULT 'My Home',
              address    VARCHAR(512) NULL,
              updated_at BIGINT       NOT NULL,
              PRIMARY KEY (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS home_locations (
              id         CHAR(36)     NOT NULL,
              user_id    CHAR(36)     NOT NULL,
              name       VARCHAR(128) NOT NULL,
              sort_order INT          NOT NULL DEFAULT 0,
              created_at BIGINT       NOT NULL,
              updated_at BIGINT       NOT NULL,
              PRIMARY KEY (id),
              KEY ix_home_locations_user (user_id, sort_order)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );

        self::ensureDeviceDisplayName();
        $stmt = $pdo->query("SHOW COLUMNS FROM devices LIKE 'location_id'");
        $row = $stmt !== false ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
        if ($row === false) {
            $pdo->exec(
                'ALTER TABLE devices ADD COLUMN location_id CHAR(36) NULL AFTER display_name'
            );
        }

        self::$homeLocationsReady = true;
    }
}
