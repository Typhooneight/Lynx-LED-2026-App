<?php
/**
 * Lynx LED 2026 — Ace Host configuration example.
 *
 * Copy to config.local.php (gitignored) on the server, or set env vars:
 *   LYNX_DB_HOST, LYNX_DB_PORT, LYNX_DB_NAME, LYNX_DB_USER, LYNX_DB_PASS, LYNX_APP_BASE
 *
 * Prefer placing config.local.php outside public_html when possible, or keep it
 * in this repo's config/ folder and deny web access via .htaccess.
 * Do not commit real credentials.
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

    // Heartbeat TTL (ms) — missed state POST → offline (see HTTP API doc).
    'device_heartbeat_ttl_ms' => 90_000,

    // Long-poll cap under PHP max_execution_time on Ace Host.
    'device_cmd_wait_ms_max' => 25_000,
];
