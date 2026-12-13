# Device type column

**Version:** `0.20.0-provisioning-qr`  
**Audience:** Admin register, iOS product chrome, per-product OTA / commands

## Column

| Column | Type | Default | Notes |
|--------|------|---------|--------|
| `devices.device_type` | `VARCHAR(32) NOT NULL` | `lynx_led` | Product key for inventory / UI / OTA |

Known values (enforced on register):

| `device_type` | Product |
|--------------|---------|
| `lynx_led` | Lynx LED Driver |
| `lynx_poolman` | Lynx PoolMan |

Migration: `sql/migrations/0004_device_type.sql`  
Ace Host auto-apply: `SchemaPatch::ensureDeviceType()` on list / register / claim / device access.

## API

### Register

`POST /api/admin/devices/register`

```json
{
  "serial": "PMAN-ABCD1234",
  "device_type": "lynx_poolman",
  "hw_revision": "esp32s3-poolman-v1",
  "notes": "optional"
}
```

Omit `device_type` → `lynx_led`. Unknown type → `400 invalid_device_type`.

On success the API sets **`display_name`** to `{product label}-{last4 of serial}` when not supplied by the client (last4 = last four alphanumeric characters of the serial):

| `device_type` | Label | Example |
|--------------|-------|---------|
| `lynx_poolman` | `Lynx PoolMan` | `Lynx PoolMan-A3F2` |
| `lynx_led` | `Lynx LED` | `Lynx LED-ABCD` |

Returned in the register JSON as `display_name` and `provisioning_blob.name` (for BLE / FACTORY write). Claim QR uses opaque `claim.qr_payload` (not a web URL) — see [`provisioning-qr-spec.md`](provisioning-qr-spec.md). Owners can rename later via Settings.

### List / inventory / claim

`GET /api/devices`, `GET /api/admin/devices`, and claim success payloads include `device_type`.

### Claim provisioning mode

Claim returns `provisioning.mode = "bluetooth"` (BLE Wi‑Fi handoff on ESP32+). SoftAP is legacy.

### Commands (device_type-aware)

`POST /api/devices/{id}/commands` (and admin alias) allowlist:

| Ops | Applies to |
|-----|------------|
| `set_levels`, `recall_preset`, `set_master`, `set_power`, `set_fade`, `set_colour_cycle` | All (LED) |
| `ota_nudge`, `ping` | All |
| `set_pump`, `set_solar`, `set_light`, `set_name`, `set_location` | `lynx_poolman` only |

Unknown op → `400 invalid_op`.

### State readback (PoolMan)

`GET /api/devices/{id}/state` keeps the existing LED `state` object. For `device_type=lynx_poolman` it also returns top-level `raw_state` decoded from `device_state.raw_state_json` (device POST body), or `null` when no row / empty. LED responses omit `raw_state`.
