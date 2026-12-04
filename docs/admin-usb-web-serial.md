# Admin USB Web Serial flash (ESP8266)

Flash Lynx LED firmware onto a **NodeMCU-style ESP8266** from the Ace Host admin SPA using the browser **Web Serial API** and Espressif’s **`esptool-js`** package. This runs on the **operator workstation**, not on the Ace Host server.

**UI:** `/lynx_led/admin/flash` (Administrator / Operator)  
**Companion firmware:** [Typhooneight/Lynx-LED-2026-Firmware](https://github.com/Typhooneight/Lynx-LED-2026-Firmware) (`platformio.ini` env `nodemcuv2`)

---

## Browser support

| Browser | Web Serial |
|---------|------------|
| Chrome / Edge (desktop) | Supported (HTTPS required) |
| Safari (macOS / iOS) | **Not supported** — admin page shows a clear unsupported message |
| Firefox | Not supported for Web Serial |

Ace Host already serves the app over HTTPS.

---

## Flash defaults (NodeMCU / ESP-12E)

| Setting | Value |
|---------|--------|
| Chip | ESP8266 |
| Board | `nodemcuv2` |
| Flash mode | `dio` |
| Flash frequency | `40m` |
| Flash size | `4MB` |
| Image offset | `0x0` (PlatformIO `.bin`) |
| Connect baud | `115200` (ROM); PlatformIO upload often uses `921600` |

### BOOT / FLASH button

Most genuine NodeMCU boards auto-enter the bootloader via **DTR/RTS** when `esptool-js` opens the port. If connect stalls:

1. Hold **FLASH** (GPIO0).
2. Tap **RESET**.
3. Release FLASH, then retry **Connect & flash**.

Cheap CH340 clones sometimes need this every time.

---

## Firmware sources

1. **GitHub Release `.bin`** — same assets as OTA (`lynx-led-esp8266-vX.Y.Z.bin`). Listed via `GET /api/admin/firmware/releases` and downloaded through `GET /api/admin/firmware/releases/{tag}/bin` (staff session; avoids browser CORS).
2. **Local `.bin`** — pick a file built with PlatformIO (`pio run -e nodemcuv2`).

### Private firmware repo

`Typhooneight/Lynx-LED-2026-Firmware` is **private**. Ace Host cannot list Releases anonymously (GitHub returns 404). Options:

1. Set **`firmware.github_token`** in `config.local.php` (fine-grained PAT with **Contents: Read** on that repo only). Never commit the token; never put it on the device.
2. Or flash a **local `.bin`** — the Admin flash page soft-degrades when listing fails / no assets exist (warning note, not a hard error).

Device OTA still expects an HTTPS URL the ESP8266 can fetch; private Release assets need a separate OTA strategy (public release assets, or server-mediated proxy) — see [`ota-github-releases.md`](ota-github-releases.md).

See also [`ota-github-releases.md`](ota-github-releases.md).

---

## Serial port dropdown

The flash page lists **authorized** Web Serial ports (USB-UART bridges the browser has already granted to this origin), with labels like `Silicon Labs CP210x · VID 10C4 · PID EA60 (#1)`.

- **Add USB device…** calls `navigator.serial.requestPort()` (Chrome/Edge picker).
- **Refresh ports** / `connect`+`disconnect` events keep the list current when you plug or unplug.
- Web Serial **does not** expose OS COM names (`COM3`, `/dev/ttyUSB0`); only USB VID/PID (and similar) after the user grants access.

## Progress & cleanup

UI phases: select port → connect → erase (optional) / write progress → hard reset → success/fail.  
On unmount or completion the SPA **disconnects and closes** the serial port so it is not left open.

---

## After a successful flash

USB flash does **not** replace provisioning. Use existing flows:

1. **Register** serial → `POST /api/admin/devices/register` (UI on the flash success panel) → claim QR.
2. Owner **claim** → SoftAP / Wi‑Fi + device token (or lab **Issue device token**).
3. Later field updates → Admin **OTA targets** (`ota_nudge`), not USB.

---

## API

| Method | Path | Purpose |
|--------|------|---------|
| GET | `/lynx_led/api/admin/firmware/releases` | List releases with `.bin` (+ flash defaults) |
| GET | `/lynx_led/api/admin/firmware/releases/{tag}/bin` | Proxy-stream the Release `.bin` |

Optional config (`config.example.php` / `config.local.php`):

| Key | Purpose |
|-----|---------|
| `firmware.github_owner` | Default `Typhooneight` |
| `firmware.github_repo` | Default `Lynx-LED-2026-Firmware` |
| `firmware.github_token` | Optional PAT for private-repo list/proxy (staff server only) |
