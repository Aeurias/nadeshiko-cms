-- Copyright (c) 2026 Nadeshiko
-- Licensed under the EUPL.
-- SPDX-License-Identifier: EUPL-1.2
--
-- Session listing support for the wow_cms database. Run this
-- against wow_cms only, after 001_identities.sql.
--
-- ip_address and user_agent are nullable because existing rows
-- have no captured value, and SessionRecord does not carry them
-- yet; a follow-up change captures them at login. VARCHAR(45)
-- holds both IPv4 and IPv6 addresses.
--
-- 001 already indexes account_id alone (idx_sessions_account_id).
-- The composite index below serves the listing query shape:
-- one account, newest first.
--
-- MariaDB 11.4 accepts ALTER TABLE ... ADD COLUMN IF NOT EXISTS,
-- but MySQL 8.0 does not. Both servers list columns and indexes in
-- information_schema, so each ALTER is built only when its object
-- is absent and then run as a prepared statement. That keeps this
-- file re-runnable: bin/migrate.php re-executes a file whose
-- checksum changed, against databases that already applied the old
-- version.

SET @add_ip_address = (
    SELECT IF(
        COUNT(*) = 0,
        'ALTER TABLE sessions ADD COLUMN ip_address VARCHAR(45) NULL',
        'SET @migration_noop = 1'
    )
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'sessions'
      AND COLUMN_NAME = 'ip_address'
);

PREPARE add_ip_address FROM @add_ip_address;
EXECUTE add_ip_address;
DEALLOCATE PREPARE add_ip_address;

SET @add_user_agent = (
    SELECT IF(
        COUNT(*) = 0,
        'ALTER TABLE sessions ADD COLUMN user_agent VARCHAR(255) NULL',
        'SET @migration_noop = 1'
    )
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'sessions'
      AND COLUMN_NAME = 'user_agent'
);

PREPARE add_user_agent FROM @add_user_agent;
EXECUTE add_user_agent;
DEALLOCATE PREPARE add_user_agent;

SET @add_account_created_index = (
    SELECT IF(
        COUNT(*) = 0,
        'ALTER TABLE sessions ADD INDEX idx_account_created (account_id, created_at)',
        'SET @migration_noop = 1'
    )
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'sessions'
      AND INDEX_NAME = 'idx_account_created'
);

PREPARE add_account_created_index FROM @add_account_created_index;
EXECUTE add_account_created_index;
DEALLOCATE PREPARE add_account_created_index;
