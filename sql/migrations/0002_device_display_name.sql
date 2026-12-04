-- Lynx LED 2026 — add owner-facing display name for Settings rename.
-- Safe to re-run: ADD COLUMN IF NOT EXISTS (MySQL 8.0.12+).

ALTER TABLE devices
  ADD COLUMN IF NOT EXISTS display_name VARCHAR(128) NULL AFTER serial;
