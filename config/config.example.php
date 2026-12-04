<?php
/**
 * Lynx LED 2026 — Ace Host configuration example.
 *
 * Copy to config.local.php (gitignored) on the server, or set env vars:
 *   LYNX_DB_HOST, LYNX_DB_PORT, LYNX_DB_NAME, LYNX_DB_USER, LYNX_DB_PASS, LYNX_APP_BASE
 *
 * Prefer placing config.local.php outside public_html when possible, or keep it
 * in this repo's config/ folder and deny web access via .htaccess.
 * Do not commit real credentials or the PDF bootstrap password.
 */
declare(strict_types=1);

return [
    'app_name' => 'Lynx LED',
    'app_base' => getenv('LYNX_APP_BASE') ?: 'https://www.typhooneight.com/lynx_led',
    'env' => getenv('LYNX_ENV') ?: 'production',

    'db' => [
        'host' => getenv('LYNX_DB_HOST') ?: 'localhost',
        'port' => (int) (getenv('LYNX_DB_PORT') ?: 3306),
        'name' => getenv('LYNX_DB_NAME') ?: 'lynx_led',
        'user' => getenv('LYNX_DB_USER') ?: 'lynx_led_user',
        // Leave empty in example; set via env or config.local.php only.
        'pass' => getenv('LYNX_DB_PASS') ?: '',
        'charset' => 'utf8mb4',
    ],

    // Session tokens (SHA-256 hashed in MySQL `sessions`).
    'session' => [
        'ttl_days' => 30,
        'cookie_name' => 'lynx_session',
        'cookie_path' => '/lynx_led',
    ],

    // Bootstrap administrator — PDF default credentials, seed only.
    // Set password in config.local.php (gitignored). After first successful
    // seed, app_settings.bootstrap.admin_seeded is true and must_change_password=1.
    // Run: php api/bin/seed-bootstrap-admin.php  OR  GET /api/auth/bootstrap
    'bootstrap' => [
        'admin_email' => getenv('LYNX_BOOTSTRAP_ADMIN_EMAIL') ?: 'admin',
        'admin_display_name' => 'Administrator',
        // Never put the real PDF password in this committed example.
        'admin_password' => getenv('LYNX_BOOTSTRAP_ADMIN_PASSWORD') ?: '',
    ],

    // Heartbeat TTL (ms) — missed state POST → offline (see HTTP API doc).
    'device_heartbeat_ttl_ms' => 90_000,

    // Long-poll cap under PHP max_execution_time on Ace Host.
    'device_cmd_wait_ms_max' => 25_000,
];
