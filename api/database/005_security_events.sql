-- Copyright (c) 2026 Nadeshiko
-- Licensed under the EUPL.
-- SPDX-License-Identifier: EUPL-1.2
--
-- Per-account security events (login history) for the wow_cms
-- database. Run this against wow_cms only, after
-- 001_identities.sql.
--
-- Every sign-in success and failure is recorded with the time,
-- IP address, user-agent and sign-in method, so the account
-- owner can see who signed in and when. account_id is a plain
-- copy of acore_auth.account.id with deliberately no foreign
-- key: that table lives in a separate database. It is NULL for
-- failures against an unknown username; canonical_username then
-- holds the lookup snapshot, while the owner-facing history
-- lists by account_id only.
--
-- event_type values mirror App\Auth\SecurityEventType exactly.
-- auth_method is free-form ('password', 'passkey',
-- 'oauth:google', ...) so a new sign-in method needs no
-- migration. VARCHAR(45) holds both IPv4 and IPv6 addresses.
-- Passwords, tokens, salts, verifiers, raw email addresses and
-- geo coordinates are never stored in this table. There is no
-- metadata JSON column: extend the table deliberately instead.
--
-- The composite index serves the owner history query shape
-- (one account, newest first); the created_at index serves the
-- retention purge. CREATE TABLE IF NOT EXISTS makes re-running
-- this file a no-op.

CREATE TABLE IF NOT EXISTS security_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    account_id INT UNSIGNED NULL COMMENT 'Plain copy of acore_auth.account.id; NULL for unknown-username failures; no FK across databases',
    canonical_username VARCHAR(32) NULL COMMENT 'Lookup snapshot; set when account_id is NULL (unknown-username failure)',
    event_type VARCHAR(48) NOT NULL COMMENT 'Mirrors App\Auth\SecurityEventType values exactly',
    auth_method VARCHAR(32) NULL COMMENT 'Free-form: password, passkey, oauth:google, ...',
    ip_address VARCHAR(45) NULL,
    user_agent VARCHAR(255) NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    INDEX idx_security_events_account_created (account_id, created_at),
    INDEX idx_security_events_created_at (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
