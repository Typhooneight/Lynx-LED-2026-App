-- Lynx LED 2026 — MySQL 8 schema v1 (Ace Host)
-- Apply as the cPanel DB user with rights on this database only.

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------------------
-- Users & auth
-- ---------------------------------------------------------------------------

CREATE TABLE users (
  id                   CHAR(36)     NOT NULL,
  email                VARCHAR(255) NOT NULL,
  email_verified_at    BIGINT       NULL,
  display_name         VARCHAR(255) NULL,
  password_hash        VARCHAR(255) NULL,          -- null if OAuth-only
  role                 ENUM('administrator', 'operator', 'standard')
                       NOT NULL DEFAULT 'standard',
  must_change_password TINYINT(1)   NOT NULL DEFAULT 0,
  is_active            TINYINT(1)   NOT NULL DEFAULT 1,
  created_at           BIGINT       NOT NULL,
  updated_at           BIGINT       NOT NULL,
  last_login_at        BIGINT       NULL,
  PRIMARY KEY (id),
  UNIQUE KEY ux_users_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_oauth_accounts (
  id               CHAR(36)     NOT NULL,
  user_id          CHAR(36)     NOT NULL,
  provider         ENUM('google', 'apple') NOT NULL,
  provider_subject VARCHAR(255) NOT NULL,
  created_at       BIGINT       NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY ux_oauth_provider_subject (provider, provider_subject),
  KEY ix_oauth_user (user_id),
  CONSTRAINT fk_oauth_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE sessions (
  id         CHAR(36)     NOT NULL,
  user_id    CHAR(36)     NOT NULL,
  token_hash CHAR(64)     NOT NULL,
  expires_at BIGINT       NOT NULL,
  created_at BIGINT       NOT NULL,
  revoked_at BIGINT       NULL,
  PRIMARY KEY (id),
  UNIQUE KEY ux_sessions_token (token_hash),
  KEY ix_sessions_user (user_id),
  CONSTRAINT fk_sessions_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Devices (identity contract)
-- ---------------------------------------------------------------------------

CREATE TABLE devices (
  id                 CHAR(36)     NOT NULL,
  serial             VARCHAR(32)  NOT NULL,
  device_type        VARCHAR(32)  NOT NULL DEFAULT 'lynx_led',
  hw_revision        VARCHAR(64)  NULL,
  status             ENUM(
                       'pre_provisioned', 'claimed', 'online', 'offline',
                       'revoked', 'retired'
                     ) NOT NULL DEFAULT 'pre_provisioned',
  owner_user_id      CHAR(36)     NULL,
  device_token_hash  CHAR(64)     NULL,
  claim_secret_hash  CHAR(64)     NULL,
  claim_expires_at   BIGINT       NULL,
  claim_used_at      BIGINT       NULL,
  notes              TEXT         NULL,
  firmware_version   VARCHAR(64)  NULL,
  last_seen_at       BIGINT       NULL,
  claimed_at         BIGINT       NULL,
  created_at         BIGINT       NOT NULL,
  updated_at         BIGINT       NOT NULL,
  created_by_user_id CHAR(36)     NULL,
  PRIMARY KEY (id),
  UNIQUE KEY ux_devices_serial (serial),
  KEY ix_devices_owner (owner_user_id),
  KEY ix_devices_status (status),
  KEY ix_devices_device_type (device_type),
  CONSTRAINT fk_devices_owner FOREIGN KEY (owner_user_id) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_devices_created_by FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Shares & share invites
-- ---------------------------------------------------------------------------

CREATE TABLE share_invites (
  id          CHAR(36) NOT NULL,
  device_id   CHAR(36) NOT NULL,
  created_by  CHAR(36) NOT NULL,
  secret_hash CHAR(64) NOT NULL,
  max_uses    INT      NOT NULL DEFAULT 1,
  use_count   INT      NOT NULL DEFAULT 0,
  expires_at  BIGINT   NOT NULL,
  revoked_at  BIGINT   NULL,
  created_at  BIGINT   NOT NULL,
  PRIMARY KEY (id),
  KEY ix_share_invites_device (device_id),
  CONSTRAINT fk_share_invites_device FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE,
  CONSTRAINT fk_share_invites_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT chk_share_max_uses CHECK (max_uses >= 1 AND max_uses <= 10)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE device_shares (
  id         CHAR(36) NOT NULL,
  device_id  CHAR(36) NOT NULL,
  user_id    CHAR(36) NOT NULL,
  invited_by CHAR(36) NULL,
  created_at BIGINT   NOT NULL,
  revoked_at BIGINT   NULL,
  PRIMARY KEY (id),
  UNIQUE KEY ux_device_user (device_id, user_id),
  KEY ix_device_shares_user (user_id),
  CONSTRAINT fk_device_shares_device FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE,
  CONSTRAINT fk_device_shares_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_device_shares_invited_by FOREIGN KEY (invited_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Presets & live state snapshot
-- ---------------------------------------------------------------------------
-- channels_json: array length 16 of 0..4095 (lock units in HTTP payload contract).
-- colour_groups_json: optional RGB/RGBW group defs + mode static|cycle metadata.
-- Power-restore uses last static levels only (architecture §7a).
-- Pending cmds for MQTT-style poll can live in device_command_queue (below).

CREATE TABLE device_state (
  device_id          CHAR(36) NOT NULL,
  master_level       INT      NOT NULL DEFAULT 100,
  power_on           TINYINT(1) NOT NULL DEFAULT 0,
  active_preset      INT      NULL,
  fade_ms            INT      NOT NULL DEFAULT 1000,
  channels_json      JSON     NOT NULL,
  channel_names_json JSON     NULL,
  colour_groups_json JSON     NULL,
  raw_state_json     JSON     NULL,
  updated_at         BIGINT   NOT NULL,
  PRIMARY KEY (device_id),
  CONSTRAINT fk_device_state_device FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE,
  CONSTRAINT chk_master_level CHECK (master_level >= 0 AND master_level <= 100),
  CONSTRAINT chk_fade_ms CHECK (fade_ms >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE device_presets (
  id            CHAR(36)     NOT NULL,
  device_id     CHAR(36)     NOT NULL,
  slot          INT          NOT NULL,
  name          VARCHAR(128) NOT NULL,
  channels_json JSON         NOT NULL,
  master_level  INT          NULL,
  updated_at    BIGINT       NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY ux_presets_device_slot (device_id, slot),
  KEY ix_presets_device (device_id),
  CONSTRAINT fk_presets_device FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE,
  CONSTRAINT chk_preset_slot CHECK (slot >= 1 AND slot <= 12),
  CONSTRAINT chk_preset_master CHECK (master_level IS NULL OR (master_level >= 0 AND master_level <= 100))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Command queue for MQTT-style HTTPS poll (replaces broker retained/cmd topic)
CREATE TABLE device_command_queue (
  id           CHAR(36)     NOT NULL,
  device_id    CHAR(36)     NOT NULL,
  payload_json JSON         NOT NULL,
  created_at   BIGINT       NOT NULL,
  expires_at   BIGINT       NULL,
  delivered_at BIGINT       NULL,
  acked_at     BIGINT       NULL,
  PRIMARY KEY (id),
  KEY ix_cmd_device_pending (device_id, delivered_at, created_at),
  CONSTRAINT fk_cmd_device FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Activity log
-- ---------------------------------------------------------------------------

CREATE TABLE activity_log (
  id            CHAR(36)     NOT NULL,
  created_at    BIGINT       NOT NULL,
  actor_user_id CHAR(36)     NULL,
  device_id     CHAR(36)     NULL,
  action        VARCHAR(64)  NOT NULL,
  detail_json   JSON         NULL,
  ip            VARCHAR(45)  NULL,
  user_agent    VARCHAR(512) NULL,
  PRIMARY KEY (id),
  KEY ix_activity_created (created_at),
  KEY ix_activity_device (device_id),
  KEY ix_activity_actor (actor_user_id),
  KEY ix_activity_action (action),
  CONSTRAINT fk_activity_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_activity_device FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- OTA targets
-- ---------------------------------------------------------------------------
-- Fleet default: scope='fleet' AND device_id IS NULL.
-- Per-device pin overrides fleet when present and active.
-- Partial uniqueness via generated columns (MySQL 8).
--
-- fk_ota_device uses ON DELETE RESTRICT (not CASCADE): MySQL 8.0 InnoDB on
-- Ace Host (8.0.46-cll-lve) rejects errno 1215 when CASCADE/SET NULL is paired
-- with a STORED generated column that references the same FK base column
-- (device_active_key ← device_id). Delete device OTA pins in app code before
-- deleting the device, or deactivate them first.

CREATE TABLE ota_targets (
  id             CHAR(36)     NOT NULL,
  scope          ENUM('fleet', 'device') NOT NULL,
  device_id      CHAR(36)     NULL,
  release_tag    VARCHAR(64)  NOT NULL,
  version        VARCHAR(32)  NOT NULL,
  manifest_url   VARCHAR(512) NULL,
  artifact_url   VARCHAR(512) NULL,
  sha256         CHAR(64)     NULL,
  min_hw         VARCHAR(64)  NULL,
  set_by_user_id CHAR(36)     NULL,
  set_at         BIGINT       NOT NULL,
  is_active      TINYINT(1)   NOT NULL DEFAULT 1,
  -- Generated helpers for "at most one active fleet / one active pin per device"
  fleet_active_key  VARCHAR(8)  AS (
    CASE WHEN scope = 'fleet' AND is_active = 1 THEN 'fleet' ELSE NULL END
  ) STORED,
  device_active_key CHAR(36) AS (
    CASE WHEN scope = 'device' AND is_active = 1 THEN device_id ELSE NULL END
  ) STORED,
  PRIMARY KEY (id),
  UNIQUE KEY ux_ota_fleet_active (fleet_active_key),
  UNIQUE KEY ux_ota_device_active (device_active_key),
  KEY ix_ota_targets_device (device_id),
  KEY ix_ota_targets_active (is_active, scope),
  CONSTRAINT fk_ota_device FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE RESTRICT,
  CONSTRAINT fk_ota_set_by FOREIGN KEY (set_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT chk_ota_scope_device CHECK (
    (scope = 'fleet' AND device_id IS NULL) OR
    (scope = 'device' AND device_id IS NOT NULL)
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Admin logging settings
-- ---------------------------------------------------------------------------

CREATE TABLE app_settings (
  `key`      VARCHAR(64) NOT NULL,
  value_json JSON        NOT NULL,
  updated_at BIGINT      NOT NULL,
  updated_by CHAR(36)    NULL,
  PRIMARY KEY (`key`),
  CONSTRAINT fk_settings_updated_by FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed keys (inserted by bootstrap migration / PHP, not necessarily here):
--   logging.retain_days → number
--   logging.capture_ip → true/false
--   bootstrap.admin_seeded → true after PDF admin created

SET FOREIGN_KEY_CHECKS = 1;
