-- Auto GitHub OTA check (LL-48)
-- Ace Host also applies these via SchemaPatch::ensureOtaAutoColumns().

ALTER TABLE ota_targets
  ADD COLUMN mode ENUM('target', 'hold') NOT NULL DEFAULT 'target' AFTER scope;

ALTER TABLE ota_targets
  ADD COLUMN device_type VARCHAR(32) NULL AFTER device_id;

UPDATE ota_targets
SET device_type = 'lynx_led'
WHERE scope = 'fleet' AND is_active = 1
  AND (device_type IS NULL OR device_type = '');

-- One active fleet pin/hold per device_type (replaces VARCHAR(8) 'fleet' key).
ALTER TABLE ota_targets DROP INDEX ux_ota_fleet_active;
ALTER TABLE ota_targets DROP COLUMN fleet_active_key;
ALTER TABLE ota_targets
  ADD COLUMN fleet_active_key VARCHAR(48) AS (
    CASE
      WHEN scope = 'fleet' AND is_active = 1
        THEN CONCAT('fleet:', IFNULL(NULLIF(device_type, ''), 'lynx_led'))
      ELSE NULL
    END
  ) STORED;
ALTER TABLE ota_targets ADD UNIQUE KEY ux_ota_fleet_active (fleet_active_key);

CREATE INDEX ix_ota_targets_device_type ON ota_targets (device_type);

ALTER TABLE devices
  ADD COLUMN last_ota_check_at BIGINT NULL AFTER last_seen_at;
