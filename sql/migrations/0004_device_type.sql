-- Lynx Devices — devices.device_type for multi-product inventory (LED, PoolMan, …).
-- Safe to re-run: IF NOT EXISTS / SchemaPatch also applies on Ace Host.

ALTER TABLE devices
  ADD COLUMN IF NOT EXISTS device_type VARCHAR(32) NOT NULL DEFAULT 'lynx_led'
    AFTER serial;

-- Existing rows inherit DEFAULT 'lynx_led' on ADD COLUMN.
-- Index created in SchemaPatch::ensureDeviceType() when missing (Ace Host–friendly).
