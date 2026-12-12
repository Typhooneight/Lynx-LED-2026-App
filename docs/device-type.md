# Device type column

**Version:** `0.15.0-device-type-ble`  
**Audience:** Admin register, iOS product chrome, per-product OTA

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

### List / inventory / claim

`GET /api/devices`, `GET /api/admin/devices`, and claim success payloads include `device_type`.

### Claim provisioning mode

Claim returns `provisioning.mode = "bluetooth"` (BLE Wi‑Fi handoff on ESP32+). SoftAP is legacy.
