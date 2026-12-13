# Ace Host path cutover: `/lynx_led` → `/lynxdevices`

**Canonical URL:** `https://www.typhooneight.com/lynxdevices`  
**Do not** change Ace Host nameservers. **Do not** introduce Cloudflare.

This App PR updates SPA base, API path defaults, docs, and the legacy redirect stub.
Live Ace Host symlink / `config.local.php` / OAuth Console keys are **Andrew-owned** — do not invent secrets.

---

## Ace Host deploy steps (when Andrew asks)

1. Build + sync this repo (keep existing `config.local.php`):
   ```bash
   cd web && npm ci && npm run build
   # rsync/SFTP api config public sql docs deploy → ~/lynx-led-2026-app/
   ```
2. Point the **new** public path at the app:
   ```bash
   # example — adjust to Ace Host paths
   ln -sfn /home/typhoone/lynx-led-2026-app/public /home/typhoone/public_html/lynxdevices
   ```
3. Replace the **old** app symlink with the redirect stub:
   ```bash
   rm /home/typhoone/public_html/lynx_led   # only if it is the old symlink
   mkdir -p /home/typhoone/public_html/lynx_led
   cp deploy/lynx_led-redirect/.htaccess /home/typhoone/public_html/lynx_led/.htaccess
   ```
4. Edit live `config/config.local.php` (mode 600) — **placeholders only until new OAuth keys exist**:
   ```php
   'app_base' => 'https://www.typhooneight.com/lynxdevices',
   'session' => [
       'cookie_path' => '/lynxdevices',
   ],
   // oauth.google / oauth.apple: leave empty or keep old keys until Console URIs + new secrets are ready
   ```
5. Smoke:
   - `https://www.typhooneight.com/lynxdevices/api/health` → `version` includes `lynxdevices-path`, `app_base` new
   - `https://www.typhooneight.com/lynx_led/api/health` → **308** to `/lynxdevices/api/health`
   - Email/password login on `/lynxdevices/login` (OAuth may stay 501 until Console update)

---

## OAuth Console checklist for Andrew

Register these **exact** redirect URIs (no trailing slash). Do **not** paste client secrets into git or chat — put them only in `config.local.php` / env after Console issues them.

### Google (Web application client)

| Field | Value |
|-------|--------|
| Authorized JavaScript origins | `https://www.typhooneight.com` (optional apex `https://typhooneight.com`) |
| **Authorized redirect URI (www)** | `https://www.typhooneight.com/lynxdevices/api/auth/oauth/google/callback` |
| Authorized redirect URI (apex, optional) | `https://typhooneight.com/lynxdevices/api/auth/oauth/google/callback` |

Config hooks (leave empty until new keys exist):

- `oauth.google.client_id` / `LYNX_GOOGLE_CLIENT_ID`
- `oauth.google.client_secret` / `LYNX_GOOGLE_CLIENT_SECRET`
- Optional override: `oauth.google.redirect_uri` / `LYNX_GOOGLE_REDIRECT_URI`

During cutover you may keep the **old** `/lynx_led/.../callback` URI registered until traffic stops; Ace Host will send the **new** URI once `app_base` is updated.

### Apple (Services ID — Sign in with Apple)

| Field | Value |
|-------|--------|
| Domains | `www.typhooneight.com` |
| **Return URL** | `https://www.typhooneight.com/lynxdevices/api/auth/oauth/apple/callback` |

Config hooks:

- `oauth.apple.client_id` (Services ID)
- `oauth.apple.team_id` / `key_id` / `private_key_path`
- Optional override: `oauth.apple.redirect_uri` / `LYNX_APPLE_REDIRECT_URI`

Native iOS endpoints (JSON POST — **not** Console redirect URIs):

- `POST https://www.typhooneight.com/lynxdevices/api/auth/oauth/google/native`
- `POST https://www.typhooneight.com/lynxdevices/api/auth/oauth/apple/native`

Full walkthrough: [`docs/oauth-setup.md`](oauth-setup.md).

---

## Firmware follow-ups (other repos)

App SoftAP / claim payloads now default `api_base` to  
`https://www.typhooneight.com/lynxdevices`.

Devices that already stored the old `api_base` (or firmware defaults baked at flash) keep working for **HTTP API** while the `/lynx_led` **308 redirect** stub is live. Still update firmware defaults so new flashes and BLE/SoftAP handoffs do not depend on the stub forever.

### `Typhooneight/Lynx-LED-2026-Firmware`

Expect / search for (exact strings may vary by branch):

| Concern | Expected location / pattern |
|---------|-------------------------------|
| Default `api_base` | NVS / Kconfig / `sdkconfig` defaults, SoftAP provision JSON handler, any `typhooneight.com/lynx_led` literal |
| SoftAP / captive handoff URL | Claim completion docs or captive portal that opens `https://www.typhooneight.com/lynx_led/...` |
| OTA / health base | Any compile-time `CONFIG_*` or `#define` for Ace Host root |

Change default to `https://www.typhooneight.com/lynxdevices` (no trailing slash). Keep accepting a provisioned `api_base` override from SoftAP/BLE.

### `Typhooneight/Lynx-PoolMan-2026-Firmware`

Same `api_base` default / BLE provisioning blob field. Prefer BLE handoff over SoftAP; still ship the new default for factory NVS / QR `provisioning_blob.api_base`.

### `Typhooneight/Lynx-Devices-iOS`

Any hardcoded Ace Host base (API client, deep links) must use `/lynxdevices`. Native OAuth POSTs follow `app_base`; no new Console redirect URIs for native JSON endpoints.

---

## What stays named `lynx_led`

Unchanged by this cutover:

- MySQL database / user names (e.g. `typhoone_lynx_led`)
- `devices.device_type = 'lynx_led'` product key
- Repo folder `~/lynx-led-2026-app` (optional rename later)
