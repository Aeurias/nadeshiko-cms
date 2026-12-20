-- Copyright (c) 2026 Nadeshiko
-- Licensed under the EUPL.
-- SPDX-License-Identifier: EUPL-1.2
--
-- CMS accounts schema for the wow_cms database. Forward-only:
-- run this against wow_cms only, after 001_identities.sql.
-- account_id is a plain copy of acore_auth.account.id with no
-- foreign key, because that table lives in a separate database.
--
-- verified_email is a generated stored column that mirrors email
-- only once email_verified_at is set. Its unique key therefore
-- reserves verified addresses only: MariaDB permits many NULLs,
-- so unverified rows sharing an address never block each other.
-- claimed_at stays null until a verified email is promoted.

CREATE TABLE IF NOT EXISTS cms_accounts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    account_id INT UNSIGNED NOT NULL COMMENT 'Plain copy of acore_auth.account.id; no FK across databases',
    source VARCHAR(16) NOT NULL COMMENT 'registration|claim',
    email VARCHAR(254) DEFAULT NULL,
    pending_email VARCHAR(254) DEFAULT NULL,
    email_verified_at DATETIME DEFAULT NULL,
    verified_email VARCHAR(254)
        GENERATED ALWAYS AS (CASE WHEN email_verified_at IS NOT NULL THEN email ELSE NULL END) STORED,
    created_at DATETIME NOT NULL,
    claimed_at DATETIME DEFAULT NULL,
    last_login_at DATETIME DEFAULT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_cms_accounts_account_id (account_id),
    UNIQUE KEY uq_cms_accounts_verified_email (verified_email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
