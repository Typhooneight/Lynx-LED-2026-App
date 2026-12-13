# GitHub Releases OTA — asset layout + Ace Host path

**Firmware repos (per `device_type`):**  
- `lynx_led` → [Typhooneight/Lynx-LED-2026-Firmware](https://github.com/Typhooneight/Lynx-LED-2026-Firmware)  
- `lynx_poolman` → [Typhooneight/Lynx-PoolMan-2026-Firmware](https://github.com/Typhooneight/Lynx-PoolMan-2026-Firmware)  

**Trust (v1):** HTTPS + sha256; Ace Host mediates target URL / policy. No ed25519 signing in v1.  
**Live API base:** `https://www.typhooneight.com/lynxdevices`

---

## Release assets (per tagged release)

Attach both files to the GitHub Release:

| File | Purpose |
|------|---------|
| `{bin_prefix}vX.Y.Z.bin` | Firmware image (e.g. `lynx-led-esp8266-v1.2.3.bin`) |
| `manifest.json` | Pointer + integrity for Ace Host auto OTA + admin nudge |

### `manifest.json` shape

```json
{
  "version": "1.2.3",
  "sha256": "0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef",
  "url": "https://github.com/Typhooneight/Lynx-LED-2026-Firmware/releases/download/v1.2.3/lynx-led-esp8266-v1.2.3.bin",
  "min_hw": "esp8266-pwm-v1"
}
```

| Field | Required | Notes |
|-------|----------|-------|
| `version` | yes | Semver string reported in device `state.firmware_version` after flash |
| `sha256` | yes | Lowercase hex SHA-256 of the `.bin` bytes |
| `url` | yes | **HTTPS** direct download of the `.bin` (GitHub Releases CDN URL) |
| `min_hw` | optional | Device skips update if local `hw_revision` is below this label |

```bash
sha256sum lynx-led-esp8266-v1.2.3.bin
```

---

## Auto OTA (preferred — no admin nudge)

Devices rate-limit `GET /api/device/ota/check` (device Bearer + `X-Device-Id`) while STA is up. SoftAP / offline: no OTA (server returns `policy: hold` if somehow called; firmware also skips SoftAP locally).

### Resolution order

1. Active **device** pin or hold (`ota_targets` scope=`device`)
2. Active **fleet** pin or hold for that `device_type`
3. Else **auto**: latest stable GitHub Release for the product `firmware_repo` (Ace Host lists Releases with optional `firmware.github_token`)

Admin nudge is **not** required for routine updates.

### Device response (v1)

```json
{
  "v": 1,
  "policy": "auto",
  "hold": false,
  "firmware_repo": "Typhooneight/Lynx-LED-2026-Firmware",
  "target": {
    "version": "1.2.3",
    "url": "https://github.com/.../lynx-led-esp8266-v1.2.3.bin",
    "sha256": "…64 hex…",
    "min_hw": "esp8266-pwm-v1"
  },
  "check_after_s": 21600
}
```

| `policy` | Meaning |
|----------|---------|
| `hold` | Do not OTA (and do not fall back to GitHub latest while Ace Host is reachable) |
| `force` | Admin pin / force-target — apply `target` even if not newer |
| `auto` | Use `target` when present (newer-only on device); if `target` is null, firmware may poll GitHub `releases/latest` |

| Method | Path |
|--------|------|
| GET | `/lynxdevices/api/device/ota/check` |

Optional query: `?current=0.6.2` (else server uses last reported `firmware_version`).

### Private firmware repos

Set **`firmware.github_token`** in `config.local.php` (fine-grained PAT, `contents:read` on each firmware repo) or env `LYNX_FIRMWARE_GITHUB_TOKEN`.  
**Never** put a GitHub token on the device. Without a token, private-repo auto OTA soft-fails (`target: null`); public repos still work via device GitHub fallback.

### Rate limit / cache (config + admin override)

Defaults in `config.example.php` → `ota.*`; live overrides via `GET|PUT /api/admin/ota/auto` (`app_settings.ota.auto`):

| Key | Default | Notes |
|-----|---------|--------|
| `auto_check_enabled` | `true` | When false, check returns `policy: hold` |
| `auto_check_min_interval_ms` | 6h | Returned as `check_after_s` |
| `github_cache_ttl_ms` | 1h | Ace Host caches latest release per `device_type` |
| `allow_prerelease` | `false` | Prefer stable; fall back to newest if none |

---

## Admin pin / hold / force-target (optional)

1. Publish a tagged GitHub Release with `.bin` + `manifest.json`.
2. **Admin → OTA** sets fleet or per-device **target** (force) or **hold**.
3. Optional: enqueue `ota_nudge` cmd for immediate push (still supported).
4. Device `ota/check` honors pin/hold before auto GitHub latest.

### Admin API

| Method | Path | Notes |
|--------|------|-------|
| GET | `/lynxdevices/api/admin/ota/targets` | Fleets + device pins/holds (`?include_inactive=1`) |
| POST | `/lynxdevices/api/admin/ota/targets` | Set target or hold |
| POST | `/lynxdevices/api/admin/ota/targets/{id}/nudge` | Re-enqueue `ota_nudge` (not for hold) |
| POST | `/lynxdevices/api/admin/ota/targets/{id}/deactivate` | Clear active pin / fleet / hold |
| GET/PUT | `/lynxdevices/api/admin/ota/auto` | Global auto-check policy |

`POST` force-target body:

```json
{
  "scope": "fleet",
  "device_type": "lynx_led",
  "mode": "target",
  "release_tag": "v1.2.3",
  "version": "1.2.3",
  "manifest_url": "https://github.com/Typhooneight/Lynx-LED-2026-Firmware/releases/download/v1.2.3/manifest.json",
  "artifact_url": "https://github.com/Typhooneight/Lynx-LED-2026-Firmware/releases/download/v1.2.3/lynx-led-esp8266-v1.2.3.bin",
  "sha256": "0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef",
  "min_hw": "esp8266-pwm-v1",
  "nudge": false
}
```

Hold (suppress auto for one device or a product fleet):

```json
{
  "scope": "device",
  "device_id": "<uuid>",
  "mode": "hold"
}
```

Fleet scope requires `device_type` (`lynx_led`, `lynx_poolman`, …). Device scope inherits type from the device row.

If `manifest_url` is provided and `artifact_url` / `sha256` are omitted, the PHP API GETs the manifest to fill them before nudging.

Fleet nudges only hit matching `device_type` and skip devices with an **active device pin/hold**. Pre-provisioned / revoked / retired devices are never nudged.

---

## Firmware expectations (LED + PoolMan)

| Behavior | Required |
|----------|----------|
| Poll `GET /api/device/ota/check` on a rate limit while STA up | yes (auto path) |
| Honor `policy: hold` (no GitHub fallback while Ace Host answers) | yes |
| Honor `policy: force` + `target` (apply even if not newer) | yes |
| Honor `policy: auto` + `target` (newer-only) | yes |
| SoftAP / offline: skip auto check | yes |
| Handle cmd `op: ota_nudge` (admin push) | yes |
| HTTPS GET of `target.url` / nudge `url` | yes |
| Verify SHA-256 before flash | yes |
| Report new version in `state.firmware_version` | yes |

**Not in v1:** private-repo tokens on device, ed25519 signatures, rollback UI.
