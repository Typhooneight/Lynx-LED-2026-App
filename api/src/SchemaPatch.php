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
    private static bool $deviceTypeReady = false;
    private static bool $homeLocationsReady = false;
    private static bool $connectionStatusReady = false;

    /**
     * Known product keys for devices.device_type.
     * Built-ins plus any device_type from the editable firmware repository catalog.
     * @return list<string>
     */
    public static function knownDeviceTypes(): array
    {
        $types = ['lynx_led', 'lynx_poolman'];
        try {
            foreach (FirmwareReposStore::deviceTypes() as $t) {
                if ($t !== '' && !in_array($t, $types, true)) {
                    $types[] = $t;
                }
            }
        } catch (\Throwable) {
            // DB unavailable during early bootstrap — fall back to built-ins.
        }
        return $types;
    }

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

    /**
     * Ensure devices.device_type exists (multi-product: lynx_led, lynx_poolman, …).
     * Default lynx_led for existing inventory.
     */
    public static function ensureDeviceType(): void
    {
        if (self::$deviceTypeReady) {
            return;
        }

        $pdo = Database::pdo();
        $stmt = $pdo->query("SHOW COLUMNS FROM devices LIKE 'device_type'");
        $row = $stmt !== false ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
        if ($row === false) {
            // Place after serial when possible; if display_name already sits after serial, still OK.
            $pdo->exec(
                "ALTER TABLE devices ADD COLUMN device_type VARCHAR(32) NOT NULL DEFAULT 'lynx_led' AFTER serial"
            );
        }

        $idx = $pdo->query("SHOW INDEX FROM devices WHERE Key_name = 'ix_devices_device_type'");
        $idxRow = $idx !== false ? $idx->fetch(PDO::FETCH_ASSOC) : false;
        if ($idxRow === false) {
            $pdo->exec('CREATE INDEX ix_devices_device_type ON devices (device_type)');
        }

        self::$deviceTypeReady = true;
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
        self::ensureDeviceType();
        $stmt = $pdo->query("SHOW COLUMNS FROM devices LIKE 'location_id'");
        $row = $stmt !== false ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
        if ($row === false) {
            $pdo->exec(
                'ALTER TABLE devices ADD COLUMN location_id CHAR(36) NULL AFTER display_name'
            );
        }

        self::$homeLocationsReady = true;
    }

    /**
     * Ensure devices.connection_status (+ updated_at) for Wi-Fi / server presence.
     * Orthogonal to lifecycle status (pre_provisioned / claimed / online / …).
     */
    public static function ensureConnectionStatus(): void
    {
        if (self::$connectionStatusReady) {
            return;
        }

        $pdo = Database::pdo();
        $stmt = $pdo->query("SHOW COLUMNS FROM devices LIKE 'connection_status'");
        $row = $stmt !== false ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
        if ($row === false) {
            $pdo->exec(
                "ALTER TABLE devices ADD COLUMN connection_status VARCHAR(32) NOT NULL DEFAULT 'not_connected' AFTER status"
            );
        }

        $stmt2 = $pdo->query("SHOW COLUMNS FROM devices LIKE 'connection_status_updated_at'");
        $row2 = $stmt2 !== false ? $stmt2->fetch(PDO::FETCH_ASSOC) : false;
        if ($row2 === false) {
            $pdo->exec(
                'ALTER TABLE devices ADD COLUMN connection_status_updated_at BIGINT NULL AFTER connection_status'
            );
        }

        self::$connectionStatusReady = true;
    }
}
