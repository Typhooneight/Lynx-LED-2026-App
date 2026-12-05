-- Lynx LED 2026 — user home profile + named locations + device assignment.
-- Safe to re-run: IF NOT EXISTS / SchemaPatch also applies on Ace Host.

CREATE TABLE IF NOT EXISTS user_homes (
  user_id    CHAR(36)     NOT NULL,
  name       VARCHAR(128) NOT NULL DEFAULT 'My Home',
  address    VARCHAR(512) NULL,
  updated_at BIGINT       NOT NULL,
  PRIMARY KEY (user_id),
  CONSTRAINT fk_user_homes_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS home_locations (
  id         CHAR(36)     NOT NULL,
  user_id    CHAR(36)     NOT NULL,
  name       VARCHAR(128) NOT NULL,
  sort_order INT          NOT NULL DEFAULT 0,
  created_at BIGINT       NOT NULL,
  updated_at BIGINT       NOT NULL,
  PRIMARY KEY (id),
  KEY ix_home_locations_user (user_id, sort_order),
  CONSTRAINT fk_home_locations_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE devices
  ADD COLUMN IF NOT EXISTS location_id CHAR(36) NULL AFTER display_name;

-- FK optional: Ace Host may already have devices rows; add index for lookups.
-- Application clears location_id when a location is deleted.
