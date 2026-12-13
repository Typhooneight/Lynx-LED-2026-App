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
    private static bool $otaAutoReady = false;

    /**
     * Known product keys for devices.device_type.
     * Delegates to DeviceTypes (built-ins ∪ firmware repository catalog).
     * @return list<string>
     */
    public static function knownDeviceTypes(): array
    {
        return DeviceTypes::known();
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

    /**
     * Auto OTA: ota_targets.mode + device_type (per-product fleet), devices.last_ota_check_at,
     * and per-device_type fleet uniqueness via generated fleet_active_key.
     */
    public static function ensureOtaAutoColumns(): void
    {
        if (self::$otaAutoReady) {
            return;
        }

        $pdo = Database::pdo();

        $mode = $pdo->query("SHOW COLUMNS FROM ota_targets LIKE 'mode'");
        $modeRow = $mode !== false ? $mode->fetch(PDO::FETCH_ASSOC) : false;
        if ($modeRow === false) {
            $pdo->exec(
                "ALTER TABLE ota_targets
                 ADD COLUMN mode ENUM('target', 'hold') NOT NULL DEFAULT 'target' AFTER scope"
            );
        }

        $dtype = $pdo->query("SHOW COLUMNS FROM ota_targets LIKE 'device_type'");
        $dtypeRow = $dtype !== false ? $dtype->fetch(PDO::FETCH_ASSOC) : false;
        if ($dtypeRow === false) {
            $pdo->exec(
                'ALTER TABLE ota_targets
                 ADD COLUMN device_type VARCHAR(32) NULL AFTER device_id'
            );
        }

        // Backfill legacy active fleet rows as lynx_led so multi-type fleets can coexist.
        try {
            $pdo->exec(
                "UPDATE ota_targets
                 SET device_type = 'lynx_led'
                 WHERE scope = 'fleet' AND is_active = 1
                   AND (device_type IS NULL OR device_type = '')"
            );
        } catch (\Throwable) {
            // Ignore if table empty / locked.
        }

        // Recreate fleet uniqueness: one active fleet pin/hold per device_type.
        $fleetKey = $pdo->query("SHOW COLUMNS FROM ota_targets LIKE 'fleet_active_key'");
        $fleetKeyRow = $fleetKey !== false ? $fleetKey->fetch(PDO::FETCH_ASSOC) : false;
        $needsFleetKeyRebuild = false;
        if ($fleetKeyRow !== false) {
            $type = strtolower((string) ($fleetKeyRow['Type'] ?? ''));
            // Old key was VARCHAR(8) holding literal 'fleet'.
            if (preg_match('/varchar\((\d+)\)/', $type, $m) && (int) $m[1] < 48) {
                $needsFleetKeyRebuild = true;
            }
        } else {
            $needsFleetKeyRebuild = true;
        }

        if ($needsFleetKeyRebuild) {
            try {
                $pdo->exec('ALTER TABLE ota_targets DROP INDEX ux_ota_fleet_active');
            } catch (\Throwable) {
                // Index may already be absent.
            }
            if ($fleetKeyRow !== false) {
                try {
                    $pdo->exec('ALTER TABLE ota_targets DROP COLUMN fleet_active_key');
                } catch (\Throwable) {
                    // Continue; CREATE may still fail loudly below.
                }
            }
            $pdo->exec(
                "ALTER TABLE ota_targets
                 ADD COLUMN fleet_active_key VARCHAR(48) AS (
                   CASE
                     WHEN scope = 'fleet' AND is_active = 1
                       THEN CONCAT('fleet:', IFNULL(NULLIF(device_type, ''), 'lynx_led'))
                     ELSE NULL
                   END
                 ) STORED"
            );
            try {
                $pdo->exec('ALTER TABLE ota_targets ADD UNIQUE KEY ux_ota_fleet_active (fleet_active_key)');
            } catch (\Throwable) {
                // Unique may already exist after partial apply.
            }
        }

        $idx = $pdo->query("SHOW INDEX FROM ota_targets WHERE Key_name = 'ix_ota_targets_device_type'");
        $idxRow = $idx !== false ? $idx->fetch(PDO::FETCH_ASSOC) : false;
        if ($idxRow === false) {
            try {
                $pdo->exec('CREATE INDEX ix_ota_targets_device_type ON ota_targets (device_type)');
            } catch (\Throwable) {
                // ignore
            }
        }

        $checkCol = $pdo->query("SHOW COLUMNS FROM devices LIKE 'last_ota_check_at'");
        $checkRow = $checkCol !== false ? $checkCol->fetch(PDO::FETCH_ASSOC) : false;
        if ($checkRow === false) {
            $pdo->exec(
                'ALTER TABLE devices ADD COLUMN last_ota_check_at BIGINT NULL AFTER last_seen_at'
            );
        }

        self::$otaAutoReady = true;
    }
}
