# Admin USB Web Serial flash

Flash Lynx Devices firmware from the Ace Host admin SPA using the browser **Web Serial API** and Espressif’s **`esptool-js`** package. This runs on the **operator workstation**, not on the Ace Host server.

**UI:** `/lynx_led/admin/flash` (Administrator / Operator)

Firmware sources are mapped **per `device_type`**:

| `device_type` | Product | Repo | Asset prefix | Default MCU |
|---------------|---------|------|--------------|-------------|
| `lynx_led` | Lynx LED | [Lynx-LED-2026-Firmware](https://github.com/Typhooneight/Lynx-LED-2026-Firmware) | `lynx-led-esp8266-` | ESP8266 NodeMCU |
| `lynx_poolman` | Lynx PoolMan | [Lynx-PoolMan-2026-Firmware](https://github.com/Typhooneight/Lynx-PoolMan-2026-Firmware) | `lynx-poolman-esp32s3-` | ESP32-S3 |

The flash page lists every searched repository, then a **device type** control and a **release** dropdown for that type.

---

## Browser support

| Browser | Web Serial |
|---------|------------|
| Chrome / Edge (desktop) | Supported (HTTPS required) |
| Safari (macOS / iOS) | **Not supported** — admin page shows a clear unsupported message |
| Firefox | Not supported for Web Serial |

Ace Host already serves the app over HTTPS.

---

## Flash defaults

### Lynx LED (`lynx_led`)

| Setting | Value |
|---------|--------|
| Chip | ESP8266 |
| Board | `nodemcuv2` |
| Flash mode | `dio` |
| Flash frequency | `40m` |
| Flash size | `4MB` |
| Image offset | `0x0` |
| Connect baud | `115200` |

Most NodeMCU boards auto-enter the bootloader via **DTR/RTS**. If connect stalls: hold **FLASH** (GPIO0), tap **RESET**, release FLASH, retry.

### Lynx PoolMan (`lynx_poolman`)

| Setting | Value |
|---------|--------|
| Chip | ESP32-S3 |
| Board | `esp32-s3-devkitc-1` |
| Flash mode | `qio` |
| Flash frequency | `80m` |
| Flash size | `16MB` |
| Image offset | `0x0` |
| Connect baud | `115200` |

USB-CDC boards usually auto-reset. If connect stalls: hold **BOOT**, tap **RESET**, retry.

---

## Firmware sources

1. **GitHub Release `.bin`** — listed via `GET /api/admin/firmware/releases` (returns `repositories[]` with per-type releases) and downloaded through `GET /api/admin/firmware/releases/{tag}/bin?device_type=…` (staff session; avoids browser CORS).
2. **Local `.bin`** — pick a PlatformIO build for the selected product.

### Private firmware repos

Both product firmware repos may be **private**. Ace Host cannot list Releases anonymously (GitHub returns 404). Options:

1. Set **`firmware.github_token`** in `config.local.php` (fine-grained PAT with **Contents: Read** on both firmware repos). Never commit the token; never put it on the device.
2. Or flash a **local `.bin`** — the Admin flash page soft-degrades when listing fails / no assets exist (warning note, not a hard error).

Optional per-type overrides under `firmware.repos.{device_type}` (`github_owner`, `github_repo`, `bin_prefix`, `hw_revision`, `flash_defaults`). Legacy `firmware.github_repo` still overrides the `lynx_led` entry.

Device OTA still expects an HTTPS URL the MCU can fetch; private Release assets need a separate OTA strategy — see [`ota-github-releases.md`](ota-github-releases.md). The same per-`device_type` repo map unblocks OTA per product later.

---

## Serial port dropdown

The flash page lists **authorized** Web Serial ports (USB-UART bridges the browser has already granted to this origin).

- **Add USB device…** calls `navigator.serial.requestPort()`.
- **Refresh ports** / `connect`+`disconnect` events keep the list current.
- Web Serial **does not** expose OS COM names (`COM3`, `/dev/ttyUSB0`).

---

## After a successful flash

1. **Register** with the selected `device_type` + matching `hw_revision` → claim QR.
2. Owner **claim** → BLE (PoolMan / future LED) or SoftAP (legacy LED) + device token.
3. Later field updates → Admin **OTA targets** (`ota_nudge`), not USB.

---

## API

| Method | Path | Purpose |
|--------|------|---------|
| GET | `/lynx_led/api/admin/firmware/releases` | List searched repos + releases (`?device_type=` selects flat compat fields) |
| GET | `/lynx_led/api/admin/firmware/releases/{tag}/bin?device_type=` | Proxy-stream the Release `.bin` for that product |
| POST | `/lynx_led/api/admin/firmware/repositories` | Add a repo (`device_type`, `full_name` or owner/repo, `bin_prefix`, optional `label` / `hw_revision` / `chip`) |
| DELETE | `/lynx_led/api/admin/firmware/repositories/{device_type}` | Remove a repo from the search list |
| POST | `/lynx_led/api/admin/firmware/repositories/reset` | Restore built-in LED + PoolMan entries |

The editable list is stored in MySQL `app_settings` key `firmware.repositories`. Until first add/remove/reset, Ace Host uses built-in defaults (plus `config.local.php` overrides).

Response includes `repositories[]` with `device_type`, `full_name`, `html_url`, `bin_prefix`, `hw_revision`, `flash_defaults`, `releases`, and optional `warning`.
