<?php
declare(strict_types=1);

/**
 * Seed the bootstrap administrator from config.local.php.
 *
 * Usage (from repo root, when PHP CLI is available):
 *   php api/bin/seed-bootstrap-admin.php
 *
 * On Ace Host without shell: POST/GET /lynxdevices/api/auth/bootstrap after
 * setting bootstrap.admin_* in config.local.php (never commit that file).
 *
 * Do not pass the PDF password on the command line — read it from config only.
 */

require dirname(__DIR__) . '/bootstrap.php';

use Lynx\Auth\BootstrapAdmin;
use Lynx\Database;

try {
    Database::pdo();
} catch (Throwable $e) {
    fwrite(STDERR, "Database unavailable. Configure config/config.local.php first.\n");
    exit(1);
}

$result = BootstrapAdmin::ensure();
echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
exit(!empty($result['seeded']) ? 0 : 2);
