-- Copyright (c) 2026 Nadeshiko
-- Licensed under the EUPL.
-- SPDX-License-Identifier: EUPL-1.2
--
-- Identities schema for the wow_cms database: server-side sessions
-- and single-use token records. Run this against wow_cms only.
-- There is deliberately no foreign key to acore_auth: that lives
-- in a separate database, so account_id (sessions) and username
-- (token_records) are plain values copied from the game account.

CREATE TABLE IF NOT EXISTS sessions (
    token_hash CHAR(64) NOT NULL,
    account_id INT UNSIGNED NOT NULL COMMENT 'Plain copy of acore_auth.account.id; no FK across databases',
    auth_method VARCHAR(32) NOT NULL,
    csrf_hash CHAR(64) DEFAULT NULL,
    created_at DATETIME NOT NULL,
    last_seen_at DATETIME NOT NULL,
    idle_expires_at DATETIME NOT NULL,
    absolute_expires_at DATETIME NOT NULL,
    step_up_at DATETIME DEFAULT NULL,
    PRIMARY KEY (token_hash),
    INDEX idx_sessions_account_id (account_id),
    INDEX idx_sessions_idle_expires_at (idle_expires_at),
    INDEX idx_sessions_absolute_expires_at (absolute_expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Purpose values mirror App\Auth\TokenPurpose exactly:
-- 'password_reset' and 'email_verification'.
CREATE TABLE IF NOT EXISTS token_records (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    username VARCHAR(32) NOT NULL COMMENT 'Linkage by username for pending flows; no FK across databases',
    purpose ENUM('password_reset', 'email_verification') NOT NULL,
    token_hash CHAR(64) NOT NULL,
    created_at DATETIME NOT NULL,
    expires_at DATETIME NOT NULL,
    consumed_at DATETIME DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_token_records_token_hash (token_hash),
    INDEX idx_token_records_expires_at (expires_at),
    INDEX idx_token_records_username_purpose (username, purpose)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
