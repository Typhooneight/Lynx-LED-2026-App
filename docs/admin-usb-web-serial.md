# Admin USB Web Serial flash

Flash Lynx Devices firmware from the Ace Host admin SPA using the browser **Web Serial API** and Espressif’s **`esptool-js`** package. This runs on the **operator workstation**, not on the Ace Host server.

**UI:** `/lynxdevices/admin/flash` (Administrator / Operator)

Firmware sources are mapped **per `device_type`**:

| `device_type` | Product | Repo | Asset prefix | Default MCU | USB layout |
|---------------|---------|------|--------------|-------------|------------|
| `lynx_led` | Lynx LED | [Lynx-LED-2026-Firmware](https://github.com/Typhooneight/Lynx-LED-2026-Firmware) | `lynx-led-esp8266-` | ESP8266 NodeMCU | Single `.bin` @ `0x0` |
| `lynx_poolman` | Lynx PoolMan | [Lynx-PoolMan-2026-Firmware](https://github.com/Typhooneight/Lynx-PoolMan-2026-Firmware) | `lynx-poolman-esp32s3-` | ESP32-S3 | **Multi-part** (PlatformIO layout) |

The flash page lists every searched repository, then a **device type** control and a **release** dropdown for that type. Register-after-flash (claim QR / device token) is unchanged and uses the selected `device_type`.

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

### Lynx LED (`lynx_led`) — single image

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

### Lynx PoolMan (`lynx_poolman`) — ESP32-S3 multi-part

| Part | Offset |
|------|--------|
| `bootloader.bin` | `0x0` |
| `partitions.bin` | `0x8000` |
| `boot_app0.bin` | `0xe000` |
| App `lynx-poolman-esp32s3-vX.Y.Z.bin` | `0x10000` |

| Setting | Value |
|---------|--------|
| Chip | ESP32-S3 |
| Board | `esp32-s3-devkitc-1` |
| Flash mode | `keep` (do **not** rewrite bootloader header) |
| Flash frequency | `keep` |
| Flash size | `keep` |
| Connect baud | `115200` |

Release `.bin` headers are **DIO / 80m / 16MB** (even though `platformio.ini` sets `board_build.flash_mode=qio` for `qio_opi` PSRAM). Web Serial must pass `keep` so `esptool-js` does not patch bootloader byte 2 from DIO→QIO — that left PoolMan TFTs black/white after a “successful” flash.

This matches PlatformIO `pio run -t upload` layout. **Do not** write the OTA app `.bin` alone at `0x0` — that overwrites the bootloader and bricks the boot path.

USB-CDC boards usually auto-reset. If connect stalls: hold **BOOT**, tap **RESET**, retry.

Release assets must include `flash_parts.json` plus the four binaries (or at least bootloader/partitions/boot_app0 + app). Ace Host resolves the map via `GET …/flash-parts` and streams each file via `GET …/asset?name=`.

Local file mode for ESP32 accepts a merged **`.factory.bin`** only (written at `0x0`). Prefer GitHub Release multi-part when available.

---

## Firmware sources

1. **GitHub Release** — listed via `GET /api/admin/firmware/releases` and downloaded through staff proxy routes (avoids browser CORS).
2. **Local `.bin`** — ESP8266: PlatformIO app image. ESP32-S3: merged `.factory.bin` only.

### Private firmware repos

Both product firmware repos may be **private**. Set **`firmware.github_token`** in `config.local.php` (fine-grained PAT with **Contents: Read**). Never commit the token; never put it on the device. **Never overwrite `config.local.php` on deploy.**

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
3. Later field updates → Admin **OTA targets** (`ota_nudge`), not USB. OTA still uses the **app-only** `.bin` + `manifest.json`.

---

## API

| Method | Path | Purpose |
|--------|------|---------|
| GET | `/lynxdevices/api/admin/firmware/releases` | List searched repos + releases (`?device_type=` selects flat compat fields) |
| GET | `/lynxdevices/api/admin/firmware/releases/{tag}/bin?device_type=` | Proxy-stream the **app** Release `.bin` (skips `.factory.`) |
| GET | `/lynxdevices/api/admin/firmware/releases/{tag}/flash-parts?device_type=` | ESP32 multi-part map + proxy URLs |
| GET | `/lynxdevices/api/admin/firmware/releases/{tag}/asset?device_type=&name=` | Proxy a named Release asset |
| POST | `/lynxdevices/api/admin/firmware/repositories` | Add a repo |
| DELETE | `/lynxdevices/api/admin/firmware/repositories/{device_type}` | Remove a repo |
| POST | `/lynxdevices/api/admin/firmware/repositories/reset` | Restore built-in LED + PoolMan entries |

The editable list is stored in MySQL `app_settings` key `firmware.repositories`. Until first add/remove/reset, Ace Host uses built-in defaults (plus `config.local.php` overrides).
