# Home profile + locations API

**Version:** `0.12.0-home-locations`  
**Audience:** Lynx Devices iOS + SPA

## Endpoints (session Bearer)

| Method | Path | Purpose |
|--------|------|---------|
| GET | `/api/home` | Home name/address + locations list |
| PUT | `/api/home` | Upsert `{ name?, address? }` |
| GET | `/api/home/locations` | Locations only |
| POST | `/api/home/locations` | Create `{ name }` |
| PATCH | `/api/home/locations/{id}` | Rename `{ name }` |
| DELETE | `/api/home/locations/{id}` | Delete (clears `devices.location_id`) |
| PATCH | `/api/devices/{id}` | Also accepts `{ location_id }` (UUID or null) |

`GET /api/devices` includes `location_id` per device.

## Schema

- `user_homes` (per user name/address)
- `home_locations` (named rooms/areas)
- `devices.location_id` nullable

Applied automatically via `SchemaPatch::ensureHomeLocations()` on first hit (Ace Host–friendly). SQL mirror: `sql/migrations/0003_home_locations.sql`.

## Ace Host deploy

Redeploy `api/` + `public/api/` (and `sql/` optional) via existing SFTP path. **Do not overwrite `config.local.php`.** After deploy, confirm:

```bash
curl -sS https://www.typhooneight.com/lynxdevices/api/health | grep home-locations
```

Then authenticated `GET /lynxdevices/api/home` should return `home` + `locations`.
