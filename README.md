# Lynx LED 2026 — Ace Host App

PHP API + MySQL 8 + React (Vite) SPA for **Ace Host shared cPanel** at  
`https://www.typhooneight.com/lynx_led`.

Device messaging is **MQTT-style HTTPS** (poll / POST) — **not** an MQTT broker.  
No Cloudflare Workers, no external VPS, no production credentials in this repo.

Companion firmware: [Typhooneight/Lynx-LED-2026-Firmware](https://github.com/Typhooneight/Lynx-LED-2026-Firmware).

---

## Layout

```
api/                 PHP library (bootstrap, router, controllers)
config/              config.example.php → copy to config.local.php (gitignored)
public/              Web root for /lynx_led (SPA build + api front controller)
  .htaccess          SPA fallback; API routed to api/index.php
  api/index.php      Front controller → ../../api/
  index.html         Vite build output
sql/migrations/      MySQL 8 schema (0001_init.sql)
web/                 React + Vite source (base: /lynx_led/)
```

---

## Ace Host deploy

### 1. Document root

Keep typhooneight.com nameservers on Ace Host / WolverineDNS (do **not** change NS).

Recommended account layout:

```
~/lynx-led-2026-app/          # full git checkout (outside or beside public_html)
  api/
  config/
  public/   ───────────────►  public_html/lynx_led/   (copy or symlink contents)
  sql/
  web/
```

- Copy or sync **`public/`** contents into **`public_html/lynx_led/`**.
- Keep **`api/`** and **`config/`** as siblings of `public/` so `public/api/index.php` can `require` `../../api/bootstrap.php`.
- If you place the whole checkout under `public_html/lynx_led/`, ensure `api/.htaccess` and `config/.htaccess` deny web access (included). Prefer keeping secrets **outside** `public_html` when possible.

SPA routes under `/lynx_led/*` fall through to `index.html` via `public/.htaccess`.  
API lives at `/lynx_led/api/*`.

### 2. MySQL

1. In cPanel → **MySQL® Databases**: create a database and user; grant the user all privileges on that DB.
2. Apply the schema:

   ```bash
   mysql -u YOUR_DB_USER -p YOUR_DB_NAME < sql/migrations/0001_init.sql
   ```

   Or import `sql/migrations/0001_init.sql` in phpMyAdmin.

   Note: `ota_targets.fk_ota_device` is **`ON DELETE RESTRICT`** (not `CASCADE`) because MySQL 8 InnoDB rejects CASCADE on a column that also feeds a STORED generated unique key (`device_active_key`). Clear device OTA pins in app code before deleting a device.

3. Configure credentials (pick one):

   - Copy `config/config.example.php` → `config/config.local.php` and set `db.*` (file is gitignored), **or**
   - Set env vars: `LYNX_DB_HOST`, `LYNX_DB_PORT`, `LYNX_DB_NAME`, `LYNX_DB_USER`, `LYNX_DB_PASS`, optional `LYNX_APP_BASE`.

**Do not commit real passwords.** Bootstrap admin seeding (PDF password → force change) is a later phase.

### 3. Build the SPA

```bash
cd web
npm install
npm run build
```

Output lands in `public/` (`emptyOutDir: false` preserves `api/` and `.htaccess`).  
Then sync `public/` to `public_html/lynx_led/`.

### 4. Smoke check

- UI: `https://www.typhooneight.com/lynx_led`
- Health: `https://www.typhooneight.com/lynx_led/api/health`

TLS: use existing Let’s Encrypt on Ace Host (HTTPS).

---

## Local development

```bash
# Terminal A — PHP API (router script maps /lynx_led/api → public/api)
cd /path/to/repo
php -S 127.0.0.1:8080 -t public public/router-dev.php

# Terminal B — Vite
cd web
npm install
npm run dev
```

Vite proxies `/lynx_led/api` to `http://127.0.0.1:8080`.

Optional: copy `config/config.example.php` → `config/config.local.php` and point at a local MySQL.

---

## API stubs (scaffold)

| Method | Path | Notes |
|--------|------|--------|
| GET | `/lynx_led/api/health` | Live; reports DB reachability |
| POST | `/lynx_led/api/auth/login` | 501 stub |
| POST | `/lynx_led/api/auth/logout` | 501 stub |
| GET | `/lynx_led/api/auth/me` | 501 stub |
| POST | `/lynx_led/api/auth/change-password` | 501 stub |
| POST | `/lynx_led/api/device/state` | 501 stub · logical `lynx/{id}/state` |
| GET | `/lynx_led/api/device/cmd` | 501 stub · logical `lynx/{id}/cmd` |
| POST | `/lynx_led/api/device/cmd/ack` | 501 stub |
| POST | `/lynx_led/api/device/lwt` | 501 stub · logical `lynx/{id}/lwt` |

Device auth (later): `Authorization: Bearer <device_token>` + `X-Device-Id`.

---

## SPA shells

| Route | Purpose |
|-------|---------|
| `/lynx_led/` | Home + API health ping |
| `/lynx_led/levels` | Levels placeholder |
| `/lynx_led/presets` | Presets placeholder |
| `/lynx_led/settings` | Settings placeholder |
| `/lynx_led/admin` | Admin hub + users / inventory / activity stubs |

---

## Next phases

Auth + bootstrap admin → device claim/register → cmd/state MySQL loop → USB inventory stubs → OTA → voice.
