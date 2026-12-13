# SoftAP Wi‑Fi handoff (post-claim) — **legacy**

> **Superseded for new devices:** claim now returns `provisioning.mode = "bluetooth"`.  
> App + ESP32 firmware provision Wi‑Fi over **Bluetooth LE** (see PoolMan / Lynx Devices handoff).  
> SoftAP remains documented for ESP8266-era LED firmware only until that fleet moves to ESP32.

**Contract:** device identity §7.2 (historical SoftAP)  
**SPA:** `/lynxdevices/claim` success → SoftAP provision panel (legacy)  
**Lab:** Admin → USB flash → Issue device token → same panel (token in memory only)

---

## Flow

1. Owner opens claim QR → signs in → **Claim this device**.
2. PHP returns `provisioning.device_token` **once** (and `ap_ssid_prefix`, `http.api_base`).
3. SPA keeps the token **in memory only** — never logged, never re-shown in inventory, cleared after send/skip/leave.
4. User joins device SoftAP `Lynx-{last 4 of serial}` (firmware `softApSsid`).
5. User enters home `wifi_ssid` / `wifi_password` → Submit.
6. SPA POSTs to SoftAP, then device joins STA and POSTs `state` online.

## SoftAP request (exact field names)

`POST http://192.168.4.1/`  
`Content-Type: application/json`

```json
{
  "wifi_ssid": "...",
  "wifi_password": "...",
  "device_id": "<uuid>",
  "device_token": "<token>",
  "api_base": "https://www.typhooneight.com/lynxdevices"
}
```

**Safari / iPhone fallback:** HTTPS pages cannot `fetch` HTTP SoftAP (mixed content). The UI offers a top-level **form POST** with the **same field names** (`application/x-www-form-urlencoded`). Firmware SoftAP should accept JSON (primary) and urlencoded (Safari).

## UX notes

| Step | Behaviour |
|------|-----------|
| Join SoftAP | Manual: Settings → Wi‑Fi → `Lynx-XXXX` (iOS cannot join programmatically) |
| Check SoftAP | Probes `http://192.168.4.1/`; explains unreachable vs mixed-content |
| Already online / skip | Shown when `GET /api/devices` reports `status: online`; always-available skip link too |
| After success | Token cleared; links to Levels / Settings |

## Test with SoftAP firmware

Firmware SoftAP captive worker is a follow-up in `Lynx-LED-2026-Firmware` (STA + `softApSsid` helper exist; captive HTTP POST not on main yet).

When SoftAP firmware is flashed:

1. Register + flash (Admin USB) or burn `device_id` via NVS.
2. Claim QR on phone → SoftAP panel → join `Lynx-XXXX`.
3. Submit home Wi‑Fi → device should leave AP, join STA, `POST /api/device/state`.
4. Confirm inventory/Levels show **online**.
5. Confirm token never appears in UI after leave; Ace Host logs must not print it.

Lab without claim: Issue device token on USB flash page → SoftAP panel immediately.

## CORS (firmware)

For JSON `fetch` from `https://www.typhooneight.com`, SoftAP should respond with:

- `Access-Control-Allow-Origin: https://www.typhooneight.com` (or `*`)
- `Access-Control-Allow-Headers: Content-Type`
- `Access-Control-Allow-Methods: GET, POST, OPTIONS`

Form navigation does not need CORS.
