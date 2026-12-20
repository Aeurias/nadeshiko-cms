-- Copyright (c) 2026 Nadeshiko
-- Licensed under the EUPL.
-- SPDX-License-Identifier: EUPL-1.2
--
-- Rate limit counters for the wow_cms database: one row per
-- (scope, identifier) bucket. Run this against wow_cms only.
-- Counters deliberately live here and never in acore_auth
-- (failed_logins / locked stay untouched by the CMS).
--
-- The raw IP address, email or username is never stored.
-- key_hash is the hex SHA-256 of scope:identifier, and
-- bucket_key is scope:key_hash, so a single-column primary key
-- lookup reaches the one bucket row. scope is VARCHAR rather
-- than ENUM so that adding a scope later needs no migration;
-- ProgressiveDelayPolicy validates the allowed values in code.
-- Scope values: 'login_ip', 'login_account', 'register_ip',
-- 'reset_ip', 'reset_account'. The window_start index exists
-- for a future purge of expired rows.

CREATE TABLE IF NOT EXISTS rate_limit_counters (
    bucket_key VARCHAR(191) NOT NULL COMMENT 'scope:key_hash; single-column PK for one-row lookups',
    scope VARCHAR(32) NOT NULL,
    key_hash CHAR(64) NOT NULL COMMENT 'Hex SHA-256 of scope:identifier; raw identifier never stored',
    window_start DATETIME NOT NULL,
    attempts INT UNSIGNED NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (bucket_key),
    UNIQUE KEY uq_rate_limit_counters_scope_key_hash (scope, key_hash),
    INDEX idx_rate_limit_counters_window_start (window_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
