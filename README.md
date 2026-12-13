# Lynx Devices — Ace Host App (Lynx LED 2026)

PHP API + MySQL 8 + React (Vite) **admin** SPA for **Ace Host shared cPanel** at  
`https://www.typhooneight.com/lynxdevices`.

Product umbrella: **Lynx Devices**. This web surface is platform administration
(inventory, OTA, flash, users, provisioning). Homeowner device control is the native
Swift iPhone app.

Device messaging is **MQTT-style HTTPS** (poll / POST) — **not** an MQTT broker.  
No Cloudflare Workers, no external VPS, no production credentials in this repo.

Companion firmware: [Typhooneight/Lynx-LED-2026-Firmware](https://github.com/Typhooneight/Lynx-LED-2026-Firmware).

---

## Layout

```
api/                 PHP library (bootstrap, router, controllers, auth)
config/              config.example.php → copy to config.local.php (gitignored)
public/              Web root for /lynxdevices (SPA build + api front controller)
  .htaccess          SPA fallback; API routed to api/index.php
  api/index.php      Front controller → ../../api/
  index.html         Vite build output
sql/migrations/      MySQL 8 schema (0001_init.sql)
web/                 React + Vite source (base: /lynxdevices/)
```

---

## Auth (local + Google / Apple OAuth)

| Method | Path | Notes |
|--------|------|--------|
| POST | `/lynxdevices/api/auth/register` | Standard role account |
| POST | `/lynxdevices/api/auth/login` | Email **or** username (`login` / `username` / `email`); Bearer + cookie |
| POST | `/lynxdevices/api/auth/logout` | Revokes session |
| GET | `/lynxdevices/api/auth/me` | Current user |
| POST | `/lynxdevices/api/auth/change-password` | Clears `must_change_password` |
| GET/POST | `/lynxdevices/api/auth/bootstrap` | Seeds bootstrap admin from `config.local.php` (idempotent) |
| GET | `/lynxdevices/api/auth/oauth/status` | Which providers are configured (`enabled`) |
| GET | `/lynxdevices/api/auth/oauth/google` | Start Google OAuth (**501** until `oauth.google.*` set) |
| GET | `/lynxdevices/api/auth/oauth/google/callback` | Google redirect URI |
| GET | `/lynxdevices/api/auth/oauth/apple` | Start Apple Sign In (**501** until `oauth.apple.*` set) |
| POST | `/lynxdevices/api/auth/oauth/apple/callback` | Apple return URL (`form_post`) |

SPA: `/lynxdevices/login`, `/oauth/callback`, `/register`, `/change-password`.  
OAuth links into `users` + `user_oauth_accounts` (match subject, else email, else create). Secrets only in `config.local.php` / env — see [`docs/oauth-setup.md`](docs/oauth-setup.md). Admin routes require Administrator or Operator; forced password change blocks admin until completed. Passwords are stored with PHP `password_hash` only.

### Bootstrap admin (PDF seed — not in git)

1. Put the PDF bootstrap password in **`config/config.local.php`** only:

   ```php
   'bootstrap' => [
       'admin_email' => 'admin',
       'admin_display_name' => 'Administrator',
       'admin_password' => '…PDF password…',
   ],
   ```

2. Seed once:

   ```bash
   php api/bin/seed-bootstrap-admin.php
   ```

   On Ace Host without shell: `GET https://www.typhooneight.com/lynxdevices/api/auth/bootstrap`  
   (also runs automatically on login/register/me when config password is set).

3. Sign in with username **`admin`** (not an email) on `/lynxdevices/login` → forced **Change password** → then Admin works.  
   Activity: `admin.bootstrap_seeded`, `admin.password_changed`.  
   **Never commit** the PDF password.

See `config/config.local.php.example`.

---

## Ace Host deploy

### 1. Document root

Keep typhooneight.com nameservers on Ace Host / WolverineDNS (do **not** change NS).

Recommended account layout:

```
~/lynx-led-2026-app/          # full tree (outside public_html)
  api/
  config/   # config.local.php mode 600
  public/   ───────────────►  public_html/lynxdevices  (symlink or sync)
  sql/
  web/
  deploy/lynx_led-redirect/ ─► public_html/lynx_led  (308 → /lynxdevices)
```

Path cutover steps + OAuth Console checklist: [`docs/path-cutover.md`](docs/path-cutover.md).

### 2. MySQL

1. cPanel → MySQL® Databases: DB + user + privileges.
2. Apply `sql/migrations/0001_init.sql` (phpMyAdmin or CLI).  
   Note: `ota_targets.fk_ota_device` is **`ON DELETE RESTRICT`**.
3. Configure `config/config.local.php` (DB + bootstrap password). **Do not commit.**

### 3. Build + sync

```bash
cd web && npm ci && npm run build
# SFTP/rsync api config public sql → ~/lynx-led-2026-app/
# Do NOT overwrite config.local.php with empty credentials
```

### 4. Smoke

- UI: `https://www.typhooneight.com/lynxdevices`
- Health: `https://www.typhooneight.com/lynxdevices/api/health` (`auth.local: true`)
- Bootstrap: `…/api/auth/bootstrap` → `seeded: true`
- Login as bootstrap admin → change password → `/admin`
- PWA: `/lynxdevices/manifest.webmanifest` + icons; first visit shows dismissible Add to Home Screen guidance (Safari Share → Add to Home Screen; Chrome Install / Add to Home screen)

---

## Local development

```bash
# Terminal A — PHP API
php -S 127.0.0.1:8080 -t public public/router-dev.php

# Terminal B — Vite
cd web && npm install && npm run dev
```

Vite proxies `/lynxdevices/api` to `http://127.0.0.1:8080`.  
Copy `config.example.php` → `config.local.php` and point at MySQL.

---

## Device API (MQTT-style HTTPS)

Auth on every device route: `Authorization: Bearer <device_token>` (or `X-Device-Token`) **and** `X-Device-Id: <uuid>`.

| Method | Path | Notes |
|--------|------|--------|
| GET | `/lynxdevices/api/health` | Live; includes `device_api` map |
| POST | `/lynxdevices/api/device/state` | Upsert `device_state` + presence |
| GET | `/lynxdevices/api/device/cmd` | Short poll (`wait_ms=0`) or long-poll; `204` if empty |
| POST | `/lynxdevices/api/device/cmd/ack` | Sets `acked_at` on queue rows |
| POST | `/lynxdevices/api/device/lwt` | Graceful offline |

### Admin / owner (session Bearer)

| Method | Path | Who |
|--------|------|-----|
| GET | `/lynxdevices/api/devices` | My devices (owned + shared; staff sees non-retired) |
| GET | `/lynxdevices/api/devices/{device_id}/state` | Live `device_state` snapshot |
| GET | `/lynxdevices/api/devices/{device_id}/presets` | OFF metadata + slots 1–12 |
| PUT | `/lynxdevices/api/devices/{device_id}/presets/{slot}` | Save named preset snapshot |
| PATCH | `/lynxdevices/api/devices/{device_id}/fade` | Persist fade + enqueue `set_fade` |
| PATCH | `/lynxdevices/api/devices/{device_id}/channel-names` | Persist 16 channel labels |
| PUT | `/lynxdevices/api/devices/{device_id}/colour-groups` | Define RGB/RGBW groups (+ optional cycle); persists `colour_groups_json` |
| POST | `/lynxdevices/api/devices/{device_id}/colour-cycle` | Start/stop cycle on one group → enqueue `set_colour_cycle` |
| PATCH | `/lynxdevices/api/devices/{device_id}` | Owner rename (`display_name`) |
| POST | `/lynxdevices/api/devices/{device_id}/commands` | Owner / share / staff — enqueue `op` + `payload` (`recall_preset` stops cycles) |
| POST | `/lynxdevices/api/devices/claim` | Claim via QR params / JSON (`device_id` + `claim_secret`) |
| POST | `/lynxdevices/api/devices/{device_id}/shares` | Owner create share invite (secret once) |
| GET | `/lynxdevices/api/devices/{device_id}/shares` | List invites + shares |
| POST | `/lynxdevices/api/devices/{device_id}/shares/accept` | Invitee accept |
| POST | `/lynxdevices/api/devices/{device_id}/shares/revoke` | Revoke invite or share |
| GET | `/lynxdevices/api/admin/devices` | Staff inventory (`?device_type=` filter; returns `device_types` catalog) |
| POST | `/lynxdevices/api/admin/devices/register` | Admin / Operator — pre-provision + claim secret once (`device_type`: built-ins or firmware catalog keys) |
| POST | `/lynxdevices/api/admin/devices/{device_id}/reissue-claim` | Admin / Operator — rotate claim secret + return claim QR URL once |
| POST | `/lynxdevices/api/admin/devices/{device_id}/issue-token` | Admin / Operator — mint `device_token` once (smoke / SoftAP) |
| POST | `/lynxdevices/api/admin/devices/{device_id}/commands` | Admin / Operator — same enqueue |
| GET | `/lynxdevices/api/admin/ota/targets` | Active fleet + device OTA pins |
| POST | `/lynxdevices/api/admin/ota/targets` | Set fleet/device target; enqueue `ota_nudge` |
| POST | `/lynxdevices/api/admin/ota/targets/{id}/nudge` | Re-enqueue `ota_nudge` |
| POST | `/lynxdevices/api/admin/ota/targets/{id}/deactivate` | Deactivate active target |
| GET | `/lynxdevices/api/admin/firmware/releases` | Staff — firmware repos + Release `.bin` list per `device_type` |
| GET | `/lynxdevices/api/admin/firmware/releases/{tag}/bin?device_type=` | Staff — proxy-stream Release `.bin` for that product |
| POST | `/lynxdevices/api/admin/firmware/repositories` | Staff — add a firmware source repo |
| DELETE | `/lynxdevices/api/admin/firmware/repositories/{device_type}` | Staff — remove a firmware source repo |
| POST | `/lynxdevices/api/admin/firmware/repositories/reset` | Staff — restore built-in LED + PoolMan repos |

Never put device tokens or claim secrets in git, PR bodies, or public docs.

Schema patch: `sql/migrations/0002_device_display_name.sql` (also auto-applied by PHP `SchemaPatch` on first Settings/list/claim touch).

### GitHub Releases OTA

Release assets and `ota_nudge` payload: [`docs/ota-github-releases.md`](docs/ota-github-releases.md).  
Admin UI: `/lynxdevices/admin/ota` — scans GitHub Releases and auto-selects the latest firmware version.

### Admin USB Web Serial flash

First bring-up flash from Chrome/Edge: [`docs/admin-usb-web-serial.md`](docs/admin-usb-web-serial.md).  
Admin UI: `/lynxdevices/admin/flash` (`esptool-js` + Web Serial). Safari unsupported.

### Device type + Bluetooth provision

- `devices.device_type` (`lynx_led` \| `lynx_poolman` ∪ firmware catalog) — [`docs/device-type.md`](docs/device-type.md); registry `api/src/DeviceTypes.php`.
- Claim returns `provisioning.mode = "bluetooth"` (`ble_name_prefix: Lynx-`). SoftAP is **legacy** (ESP8266) — [`docs/softap-wifi-handoff.md`](docs/softap-wifi-handoff.md).

---

## SPA routes

The web SPA under `/lynxdevices` is **admin/management only**. Homeowner live control is the native Swift iPhone app ([Lynx-Devices-iOS](https://github.com/Typhooneight/Lynx-Devices-iOS)). Flip `HOMEOWNER_WEB_CONTROL` in `web/src/config/features.ts` to restore legacy web control routes.

| Route | Purpose |
|-------|---------|
| `/lynxdevices/` | Admin portal home + API health |
| `/lynxdevices/login` · `/oauth/callback` · `/register` · `/change-password` | Auth (OAuth buttons when configured) |
| `/lynxdevices/admin` · `/admin/inventory` · `/admin/flash` · `/admin/ota` · `/admin/users` · `/admin/activity` | Staff hub, inventory, USB Web Serial flash, OTA, users/activity stubs |
| `/lynxdevices/claim` · `/share` · `/levels` · `/presets` · `/settings` | Gated off by default (`HomeownerControlMoved`); code retained for reversible restore |

---

## Next phases

Voice (Google Home / Alexa account linking) after core control is solid. Legacy `/lynx_led` bookmarks redirect via `deploy/lynx_led-redirect/`.
