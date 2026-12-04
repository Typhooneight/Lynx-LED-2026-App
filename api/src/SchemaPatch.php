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
}
