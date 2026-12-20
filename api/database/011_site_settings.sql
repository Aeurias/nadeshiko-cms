-- Copyright (c) 2026 Nadeshiko
-- Licensed under the EUPL.
-- SPDX-License-Identifier: EUPL-1.2
--
-- Site-wide settings (key/value pairs) for the wow_cms
-- database. Run this against wow_cms only.
--
-- setting_key is a stable lowercase key such as
-- 'smtp.host' or 'site.name'. value_text stores the raw
-- stored form: plain text for ordinary settings, and the
-- SettingsEncryption 'enc:v1:' ciphertext for settings
-- whose is_secret flag is 1. Secrets are stored encrypted
-- by SettingsEncryption, never in plain text.
--
-- Rotating the APP_KEY from which the settings encryption
-- key is derived makes every stored secret unreadable.
-- After such a rotation, re-enter each secret value in
-- the admin interface. Ordinary plain settings are not
-- affected by a rotation.
--
-- CREATE TABLE IF NOT EXISTS makes re-running this file
-- a no-op.

CREATE TABLE IF NOT EXISTS site_settings (
    setting_key VARCHAR(64) NOT NULL COMMENT 'Stable setting key, validated by SiteSettingRecord',
    is_secret TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 when value_text holds an encrypted secret',
    value_text MEDIUMTEXT NOT NULL COMMENT 'Raw stored value: plain text, or enc:v1: ciphertext for secrets',
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (setting_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
