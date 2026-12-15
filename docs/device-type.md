# Device type column

**Version:** `0.21.0-multi-device`  
**Audience:** Admin register / inventory, iOS product chrome, per-product OTA / commands

## Column

| Column | Type | Default | Notes |
|--------|------|---------|--------|
| `devices.device_type` | `VARCHAR(32) NOT NULL` | `lynx_led` | Product key for inventory / UI / OTA |

Known values (enforced on register + inventory filter):

| `device_type` | Product | Notes |
|--------------|---------|--------|
| `lynx_led` | Lynx LED Driver | Built-in |
| `lynx_poolman` | Lynx PoolMan | Built-in |
| *(catalog)* | Any key added via Admin firmware repositories | e.g. garden watering, additional pool controllers |

Registry: `api/src/DeviceTypes.php` (labels, command allowlists, `raw_state` policy, serial prefixes).  
Migration: `sql/migrations/0004_device_type.sql`  
Ace Host auto-apply: `SchemaPatch::ensureDeviceType()` on list / register / claim / device access.

Adding a product: create a firmware GitHub repo entry on the USB flash page (`POST /api/admin/firmware/repositories`). That `device_type` becomes a valid register / filter key without a schema change.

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

Auto-generated serials use a type prefix (`LYNX-…`, `PMAN-…`, or derived for catalog types).

Returned in the register JSON as `display_name` and `provisioning_blob.name` (for BLE / FACTORY write). Claim QR uses opaque `claim.qr_payload` (not a web URL) — see [`provisioning-qr-spec.md`](provisioning-qr-spec.md). Owners can rename later via Settings.

### List / inventory / claim

`GET /api/devices`, claim success payloads include `device_type`.

`GET /api/admin/devices` — field inventory. Optional `?device_type=lynx_poolman` filters rows. Response includes:

- `devices[]` with `device_type` + `device_type_label`
- `device_types[]` catalog (`device_type`, `label`, `builtin`, `raw_state`)
- `filter.device_type`
- `connection_statuses`

### Claim provisioning mode

Claim returns `provisioning.mode = "bluetooth"` (BLE Wi‑Fi handoff on ESP32+). SoftAP is legacy.

### Commands (device_type-aware)

`POST /api/devices/{id}/commands` (and admin alias) allowlist via `DeviceTypes::allowedOps()`:

| Ops | Applies to |
|-----|------------|
| `set_levels`, `recall_preset`, `set_master`, `set_power`, `set_fade`, `set_colour_cycle` | All (LED surface) |
| `ota_nudge`, `ping` | All |
| `set_pump`, `set_solar`, `set_light`, `set_name`, `set_location`, `set_timezone` | `lynx_poolman` only |

Unknown op → `400 invalid_op`. New product-specific ops are added in `DeviceTypes` when firmware lands.

`set_timezone` payload (opaque enqueue; firmware interprets):

```json
{ "op": "set_timezone", "payload": { "timezone": "Australia/Sydney" } }
```

Firmware also accepts alias field `tz`. IANA zone string is stored in NVS and applied with DST via POSIX TZ.

### State readback

`GET /api/devices/{id}/state` always returns the LED `state` object and `device_type`.  
When `DeviceTypes::exposesRawState(device_type)` is true (PoolMan and any non-LED catalog product), the response also includes top-level `raw_state` decoded from `device_state.raw_state_json` (device POST body), or `null` when empty. LED responses omit `raw_state`.
