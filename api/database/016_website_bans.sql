-- Copyright (c) 2026 Nadeshiko
-- Licensed under the EUPL.
-- SPDX-License-Identifier: EUPL-1.2
--
-- Website bans for the wow_cms database. Run this against
-- wow_cms only, after 015.
--
-- account_id is the primary key and a plain copy of
-- acore_auth.account.id. There is deliberately no foreign key:
-- the game auth database and the CMS database are separate.
--
-- One row per banned account: re-banning updates the stored
-- reason, operator, ban time and expiry in place. expires_at
-- is null for a permanent ban; a ban is active while
-- expires_at is null or still in the future.
--
-- CREATE TABLE IF NOT EXISTS makes re-running this file
-- a no-op.

CREATE TABLE IF NOT EXISTS website_bans (
    account_id INT UNSIGNED NOT NULL COMMENT 'Plain copy of acore_auth.account.id; no FK across databases',
    reason VARCHAR(255) NULL COMMENT 'Operator-supplied ban reason, trimmed and capped at 255 characters',
    banned_by INT UNSIGNED NOT NULL COMMENT 'Plain copy of the acting admin account id',
    banned_at DATETIME NOT NULL COMMENT 'UTC time the ban was placed',
    expires_at DATETIME NULL COMMENT 'UTC expiry; null means the ban never expires',
    PRIMARY KEY (account_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
