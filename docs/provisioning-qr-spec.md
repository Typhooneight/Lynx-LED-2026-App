# Provisioning QR & ownership API

**Status:** Ace Host backend contract for LL-61 / LL-62 / LL-64 / LL-65  
**Audience:** Admin portal, Lynx Devices iOS, firmware FACTORY write  
**Repo mirror:** `Lynx-LED-2026-App/docs/provisioning-qr-spec.md`  
**Version:** `0.20.0-provisioning-qr`

---

## 1. Pre-provision (admin)

`POST /api/admin/devices/register` (Administrator | Operator)

Mints a permanent `serial` (or accepts one), creates a `pre_provisioned` device row, stores a hashed claim secret, and returns an **opaque** QR payload for the Lynx Devices app (not a web URL).

### Default display name

`{product label}-{last4 of serial}` where last4 is the last four alphanumeric characters of the serial.

| `device_type` | Product label | Example |
|---------------|---------------|---------|
| `lynx_poolman` | `Lynx PoolMan` | `Lynx PoolMan-A3F2` |
| `lynx_led` | `Lynx LED` | `Lynx LED-1234` |
| other `lynx_*` | derived (`lynx_garden_water` → `Lynx Garden Water`) | … |

Owners may rename later via `PATCH /api/devices/{id}`.

### Register success (excerpt)

```json
{
  "device_id": "<uuid>",
  "serial": "LYNX-XXXXA3F2",
  "device_type": "lynx_poolman",
  "display_name": "Lynx PoolMan-A3F2",
  "status": "pre_provisioned",
  "connection_status": "not_connected",
  "connection_status_label": "Not connected",
  "claim": {
    "secret": "<url-safe-base64>",
    "expires_at": "2026-12-16T12:00:00+00:00",
    "qr_payload": "lynxdevices:claim:1:<device_id>:<claim_secret>",
    "qr": {
      "v": 1,
      "kind": "claim",
      "device_id": "<uuid>",
      "claim_secret": "<url-safe-base64>"
    }
  },
  "provisioning_blob": {
    "device_id": "<uuid>",
    "device_type": "lynx_poolman",
    "serial": "LYNX-XXXXA3F2",
    "name": "Lynx PoolMan-A3F2",
    "display_name": "Lynx PoolMan-A3F2",
    "claim_secret": "<url-safe-base64>",
    "qr_payload": "lynxdevices:claim:1:<device_id>:<claim_secret>",
    "api_base": "https://www.typhooneight.com/lynxdevices"
  }
}
```

Encode **`claim.qr_payload`** into the printed / device-stored QR. Do **not** encode an `https://…` claim link for new devices.

`POST /api/admin/devices/{device_id}/reissue-claim` rotates the secret while `pre_provisioned` and returns a fresh `qr_payload` (previous payloads invalidate immediately).

Claim secret TTL: **72 hours**, single use; DB stores SHA-256 only.

---

## 2. Opaque QR payload format

Canonical QR text:

```
lynxdevices:claim:1:<device_id>:<claim_secret>
```

| Segment | Meaning |
|---------|---------|
| `lynxdevices` | Scheme (not `http` / `https`) |
| `claim` | Kind |
| `1` | Payload version (`v`) |
| `<device_id>` | UUID v4 lowercase |
| `<claim_secret>` | URL-safe base64 claim secret |

Equivalent JSON object (same fields; may be posted to the claim API or stored as NVS companion data):

```json
{ "v": 1, "kind": "claim", "device_id": "<uuid>", "claim_secret": "<secret>" }
```

Legacy `https://…/claim?d=…&c=…&v=1` strings are still **accepted** by the claim API for transition, but new admin register/reissue responses no longer emit `qr_url`.

---

## 3. Owner claim (iOS — LL-62)

`POST /api/devices/claim`  
Auth: session / OAuth bearer.

### Request shapes (any one)

Opaque payload from scanner:

```json
{ "qr_payload": "lynxdevices:claim:1:<device_id>:<claim_secret>" }
```

Aliases: `payload`, `raw` (same opaque string).

Structured fields:

```json
{ "v": 1, "kind": "claim", "device_id": "<uuid>", "claim_secret": "<secret>" }
```

Optional: `"rotate": true` for same-owner token re-mint.

### Success

Returns `device_id`, `serial`, `device_type`, `display_name`, lifecycle `status`, `connection_status` (+ label), `owner_user_id`, and `provisioning` with `mode: "bluetooth"`, `ble_name_prefix: "Lynx-"`, and one-time `device_token` when minted.

Failures: `401` / `403` / `404` / `409` / `410` (same semantics as prior claim contract).

---

## 4. Release ownership (app Remove Device)

`POST /api/devices/{device_id}/release`  
Auth: owner or administrator.

Clears owner, device token, shares/invites, location; sets `status = pre_provisioned`, `connection_status = not_connected`; mints a **fresh** claim secret + `qr_payload` so the device can be claimed again (QR re-enabled).

---

## 5. Admin unregister (LL-64)

`POST /api/admin/devices/{device_id}/unregister`  
or `DELETE /api/admin/devices/{device_id}`  
Auth: Administrator | Operator.

Permanently deletes the device registration (after clearing OTA device pins). **Frees the serial** for re-register. Distinct from owner `release` (which keeps the row and returns to pre-provisioned).

---

## 6. Connection status (LL-65)

Orthogonal to lifecycle `status` (`pre_provisioned` / `claimed` / `online` / …).

| Wire value | Label |
|------------|-------|
| `not_connected` | Not connected |
| `connecting_wifi` | Connecting to Wifi |
| `wifi_connected` | Wifi Connected |
| `connecting_server` | Connecting to Server |
| `connected_server` | Connected to Server |
| `softap_active` | SoftAP Active |

### Schema (additive)

- `devices.connection_status VARCHAR(32) NOT NULL DEFAULT 'not_connected'`
- `devices.connection_status_updated_at BIGINT NULL`
- Migration: `sql/migrations/0005_connection_status.sql`
- Ace Host auto-apply: `SchemaPatch::ensureConnectionStatus()`

### Device report

- `POST /api/device/connection-status` — body `{ "v": 1, "device_id": "<uuid>", "connection_status": "connecting_wifi" }` (Bearer device token).
- Optional `connection_status` on `POST /api/device/state`. If omitted and `online: true`, server sets `connected_server`.
- `POST /api/device/lwt` sets `not_connected`.

### Readback

Inventory, `GET /api/devices`, `GET /api/devices/{id}/state`, and claim success include `connection_status` + `connection_status_label`.

---

## 7. Deploy notes

- Prefer additive migrations / `SchemaPatch` (no wipe).
- **Never overwrite** Ace Host `config/config.local.php` on deploy.
