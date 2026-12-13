<?php
/**
 * Lynx Devices 2026 — Ace Host configuration example.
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
    'app_name' => 'Lynx Devices',
    'app_base' => getenv('LYNX_APP_BASE') ?: 'https://www.typhooneight.com/lynxdevices',
    'env' => getenv('LYNX_ENV') ?: 'production',

    'db' => [
        'host' => getenv('LYNX_DB_HOST') ?: 'localhost',
        'port' => (int) (getenv('LYNX_DB_PORT') ?: 3306),
        // MySQL schema names may still use lynx_led — that is unrelated to the public URL path.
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
        'cookie_path' => '/lynxdevices',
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

    // Google OAuth + Apple Sign In — leave empty to keep providers gated (501).
    // Full setup: docs/oauth-setup.md. Never commit real client secrets or .p8 keys.
    'oauth' => [
        // Optional HMAC secret for OAuth CSRF state; auto-derived if empty.
        'state_secret' => getenv('LYNX_OAUTH_STATE_SECRET') ?: '',
        'google' => [
            'enabled' => true,
            'client_id' => getenv('LYNX_GOOGLE_CLIENT_ID') ?: '',
            'client_secret' => getenv('LYNX_GOOGLE_CLIENT_SECRET') ?: '',
            // Defaults to {app_base}/api/auth/oauth/google/callback
            'redirect_uri' => getenv('LYNX_GOOGLE_REDIRECT_URI') ?: '',
            // Native Lynx Devices iOS OAuth client (optional if app sets serverClientID = web client_id)
            'ios_client_id' => getenv('LYNX_GOOGLE_IOS_CLIENT_ID') ?: '',
        ],
        'apple' => [
            'enabled' => true,
            // Services ID (e.g. com.typhooneight.lynxled.web)
            'client_id' => getenv('LYNX_APPLE_CLIENT_ID') ?: '',
            'team_id' => getenv('LYNX_APPLE_TEAM_ID') ?: '',
            'key_id' => getenv('LYNX_APPLE_KEY_ID') ?: '',
            // Inline PEM (use \n for newlines) OR path relative to repo root / absolute.
            'private_key' => getenv('LYNX_APPLE_PRIVATE_KEY') ?: '',
            'private_key_path' => getenv('LYNX_APPLE_PRIVATE_KEY_PATH') ?: '',
            // Defaults to {app_base}/api/auth/oauth/apple/callback
            'redirect_uri' => getenv('LYNX_APPLE_REDIRECT_URI') ?: '',
            // Native Lynx Devices iOS (identity_token aud = App ID / bundle id)
            'ios_bundle_id' => getenv('LYNX_APPLE_IOS_BUNDLE_ID') ?: 'com.typhooneight.lynxdevices',
        ],
    ],

    // Heartbeat TTL (ms) — missed state POST → offline (see HTTP API doc).
    'device_heartbeat_ttl_ms' => 90_000,

    // Long-poll cap under PHP max_execution_time on Ace Host.
    'device_cmd_wait_ms_max' => 25_000,

    // Companion firmware GitHub Releases (USB flash + OTA asset listing + auto OTA).
    // Mapped per devices.device_type. Repos may be private — set github_token
    // (fine-grained PAT, contents:read on both firmware repos) in config.local.php
    // so Ace Host can list/proxy Release .bin assets and answer device ota/check.
    // Never put a token on the device. Without a token, Admin → USB flash still
    // works via local .bin; auto OTA for private repos will soft-fail until set.
    // Legacy github_repo still overrides the lynx_led entry when firmware.repos is omitted.
    'firmware' => [
        'github_owner' => getenv('LYNX_FIRMWARE_GITHUB_OWNER') ?: 'Typhooneight',
        'github_repo' => getenv('LYNX_FIRMWARE_GITHUB_REPO') ?: 'Lynx-LED-2026-Firmware',
        'github_token' => getenv('LYNX_FIRMWARE_GITHUB_TOKEN') ?: '',
        'repos' => [
            'lynx_led' => [
                'github_repo' => 'Lynx-LED-2026-Firmware',
            ],
            'lynx_poolman' => [
                'github_repo' => 'Lynx-PoolMan-2026-Firmware',
            ],
        ],
    ],

    // Device auto OTA (GET /api/device/ota/check). Admin can override via
    // GET|PUT /api/admin/ota/auto (stored in app_settings.ota.auto).
    // Defaults below apply until that row exists.
    'ota' => [
        'auto_check_enabled' => true,
        // Minimum gap between device checks (also returned as check_after_ms).
        'auto_check_min_interval_ms' => 21_600_000, // 6 hours
        // Ace Host caches GitHub latest release per device_type.
        'github_cache_ttl_ms' => 3_600_000, // 1 hour
        'allow_prerelease' => false,
    ],
];
