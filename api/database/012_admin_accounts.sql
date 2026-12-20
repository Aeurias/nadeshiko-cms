-- Copyright (c) 2026 Nadeshiko
-- Licensed under the EUPL.
-- SPDX-License-Identifier: EUPL-1.2
--
-- Admin accounts for the wow_cms database. Run this against
-- wow_cms only, after 011.
--
-- account_id is the primary key and a plain copy of
-- acore_auth.account.id. There is deliberately no foreign key:
-- the game auth database and the CMS database are separate.
--
-- granted_by records who granted the admin role, trimmed and
-- capped at 64 characters in code. granted_at is the UTC grant
-- time and is preserved when a grant is repeated.
--
-- CREATE TABLE IF NOT EXISTS makes re-running this file
-- a no-op.

CREATE TABLE IF NOT EXISTS admin_accounts (
    account_id INT UNSIGNED NOT NULL COMMENT 'Plain copy of acore_auth.account.id; no FK across databases',
    granted_by VARCHAR(64) NULL COMMENT 'Operator who granted admin, trimmed and capped at 64 characters',
    granted_at DATETIME NOT NULL COMMENT 'UTC grant time, preserved on re-grant',
    PRIMARY KEY (account_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
