-- Copyright (c) 2026 Nadeshiko
-- Licensed under the EUPL.
-- SPDX-License-Identifier: EUPL-1.2
--
-- Announcements for the wow_cms database. Run this against
-- wow_cms only, after 014_passkey_challenges.sql.
--
-- One row per announcement or changelog entry. The type column
-- folds the realm changelog into this table: 'announcement' for
-- a normal announcement, 'changelog' for a changelog entry.
-- slug is unique and stable once created; the admin edit form
-- never changes it.
--
-- published_at is NULL for a draft. A row is public only when
-- published_at is set and is not in the future (UTC). Future
-- values are scheduled entries and stay hidden until their
-- time passes.
--
-- created_by is a plain copy of acore_auth.account.id with
-- deliberately no foreign key: that table lives in a separate
-- database. created_at and updated_at are UTC datetimes; the
-- repository maintains updated_at on every edit.
--
-- The composite index serves the public listing query shape
-- (published rows, newest first). CREATE TABLE IF NOT EXISTS
-- makes re-running this file a no-op.

CREATE TABLE IF NOT EXISTS announcements (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    slug VARCHAR(80) NOT NULL COMMENT 'Stable URL slug, unique',
    title VARCHAR(160) NOT NULL,
    body MEDIUMTEXT NOT NULL COMMENT 'Plain text; rendered escaped, never as HTML',
    type VARCHAR(16) NOT NULL COMMENT 'AnnouncementType value: announcement or changelog',
    published_at DATETIME NULL COMMENT 'NULL means draft; future means scheduled',
    created_by INT UNSIGNED NOT NULL COMMENT 'Plain copy of acore_auth.account.id; no FK across databases',
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_announcements_slug (slug),
    INDEX idx_announcements_published (published_at, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
