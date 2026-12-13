# GitHub Releases OTA — asset layout + Ace Host path

**Firmware repo:** [Typhooneight/Lynx-LED-2026-Firmware](https://github.com/Typhooneight/Lynx-LED-2026-Firmware)  
**Trust (v1):** HTTPS + sha256; server mediates target URL. No ed25519 signing in v1.

---

## Release assets (per tagged release)

Attach both files to the GitHub Release:

| File | Purpose |
|------|---------|
| `lynx-led-esp8266-vX.Y.Z.bin` | Firmware image (ESP8266 / NodeMCU) |
| `manifest.json` | Pointer + integrity for the Ace Host OTA path |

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
| `min_hw` | optional | Device skips nudge if local `hw_revision` is below this label |

Example checksum:

```bash
sha256sum lynx-led-esp8266-v1.2.3.bin
```

---

## Ace Host flow

1. Publish a tagged GitHub Release with `.bin` + `manifest.json`.
2. Admin/Operator opens **Admin → OTA**. The page scans
   `GET /api/admin/firmware/releases` (GitHub Releases with `lynx-led-esp8266-*.bin`)
   and **auto-selects the latest stable tag** (falls back to newest prerelease).
   Choose fleet or a per-device pin; advanced URL/sha256 fields stay optional
   (server resolves `sha256` / `min_hw` from `manifest.json` when omitted).
3. PHP stores a row in `ota_targets` and (by default) enqueues `ota_nudge` cmds.
4. Device polls `GET /api/device/cmd`, receives:

```json
{
  "op": "ota_nudge",
  "payload": {
    "version": "1.2.3",
    "url": "https://github.com/.../lynx-led-esp8266-v1.2.3.bin",
    "sha256": "…64 hex…",
    "min_hw": "esp8266-pwm-v1"
  }
}
```

5. Device downloads over HTTPS, verifies sha256, flashes, reboots, and reports the new `firmware_version` on the next `state` POST.
6. Inventory (`GET /api/admin/devices`) shows `firmware_version` + `last_seen_at`.

### Admin API

| Method | Path | Notes |
|--------|------|-------|
| GET | `/lynxdevices/api/admin/ota/targets` | Active fleet + device pins (`?include_inactive=1` for history) |
| POST | `/lynxdevices/api/admin/ota/targets` | Set target; body below |
| POST | `/lynxdevices/api/admin/ota/targets/{id}/nudge` | Re-enqueue `ota_nudge` |
| POST | `/lynxdevices/api/admin/ota/targets/{id}/deactivate` | Clear active pin / fleet |

`POST` body:

```json
{
  "scope": "fleet",
  "release_tag": "v1.2.3",
  "version": "1.2.3",
  "manifest_url": "https://github.com/Typhooneight/Lynx-LED-2026-Firmware/releases/download/v1.2.3/manifest.json",
  "artifact_url": "https://github.com/Typhooneight/Lynx-LED-2026-Firmware/releases/download/v1.2.3/lynx-led-esp8266-v1.2.3.bin",
  "sha256": "0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef",
  "min_hw": "esp8266-pwm-v1",
  "nudge": true
}
```

For a device pin, set `"scope": "device"` and `"device_id": "<uuid>"`.

If `manifest_url` is provided and `artifact_url` / `sha256` are omitted, the PHP API attempts an HTTPS GET of the manifest to fill them before nudging.

Fleet nudges skip devices that already have an **active device pin**. Pre-provisioned / revoked / retired devices are never nudged.

---

## Firmware expectations (companion repo)

| Behavior | Required |
|----------|----------|
| Handle cmd `op: ota_nudge` | yes |
| HTTPS GET of `payload.url` | yes (BearSSL / `WiFiClientSecure`) |
| Verify SHA-256 of downloaded image | yes |
| Honor `min_hw` (skip + ack `ignored` if incompatible) | recommended |
| Skip if already on `payload.version` | recommended |
| Flash via ESP8266 HTTPUpdate / Updater API | yes |
| Report new version in `state.firmware_version` | yes |
| Ack cmd (`ok` / `error` / `ignored`) | yes |

**Not in v1:** private-repo tokens on device, ed25519 signatures, rollback UI.

See project store `internal/ota-firmware-followup.md` for the firmware PR checklist when this checkout cannot open the firmware repo.
