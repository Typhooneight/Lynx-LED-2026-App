-- Lynx Devices — Wi-Fi / server connection status (orthogonal to lifecycle status).
-- Safe to re-run: ADD COLUMN IF NOT EXISTS (MySQL 8.0.12+). Ace Host also applies via SchemaPatch.

ALTER TABLE devices
  ADD COLUMN IF NOT EXISTS connection_status VARCHAR(32) NOT NULL DEFAULT 'not_connected'
    AFTER status;

ALTER TABLE devices
  ADD COLUMN IF NOT EXISTS connection_status_updated_at BIGINT NULL
    AFTER connection_status;

-- Values (app/API): not_connected | connecting_wifi | wifi_connected |
-- connecting_server | connected_server | softap_active
