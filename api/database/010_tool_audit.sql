-- Copyright (c) 2026 Nadeshiko
-- Licensed under the EUPL.
-- SPDX-License-Identifier: EUPL-1.2
--
-- Player tool audit rows for the wow_cms database. Run this
-- against wow_cms only, after 005_security_events.sql.
--
-- One row per SOAP tool run: the acting account, the tool key,
-- the character name snapshot, the outcome and the time. The
-- tool values mirror the SoapGateway template keys exactly
-- ('character.unstuck', 'send.items', 'mail.return',
-- 'item.restore', 'character.pdump'). actor_account_id is a
-- plain copy of acore_auth.account.id with deliberately no
-- foreign key: that table lives in a separate database.
--
-- item_id is the tool's numeric subject id: the item entry for
-- 'send.items', the recovery-item id for 'item.restore', and
-- the mail id for 'mail.return'. It is NULL for tools with no
-- numeric subject. No SOAP command text, credential, subject
-- or body text is ever stored in this table.
--
-- The composite index serves the per-account history query
-- shape (one actor, newest first); the created_at index serves
-- retention purges. CREATE TABLE IF NOT EXISTS makes re-running
-- this file a no-op.

CREATE TABLE IF NOT EXISTS tool_audit (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    actor_account_id INT UNSIGNED NOT NULL COMMENT 'Plain copy of acore_auth.account.id; no FK across databases',
    tool VARCHAR(32) NOT NULL COMMENT 'Mirrors SoapGateway template keys exactly',
    character_name VARCHAR(12) NULL,
    item_id INT UNSIGNED NULL COMMENT 'Item entry, recovery-item id or mail id, by tool; see header',
    success TINYINT(1) NOT NULL,
    error_class VARCHAR(64) NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    INDEX idx_tool_audit_actor_created (actor_account_id, created_at),
    INDEX idx_tool_audit_created_at (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
