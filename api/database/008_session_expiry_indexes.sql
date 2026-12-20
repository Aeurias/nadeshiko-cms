-- Copyright (c) 2026 Nadeshiko
-- Licensed under the EUPL.
-- SPDX-License-Identifier: EUPL-1.2
--
-- Expiry purge indexes for wow_cms sessions. Run this against
-- wow_cms only, after 001_identities.sql.
--
-- deleteExpired() now runs two single-column DELETE statements,
-- one per expiry column, so each statement can use its own index
-- instead of a full scan with an OR predicate. 001 already
-- creates both indexes under these names on a fresh database,
-- so this file adds only the indexes a database is missing and
-- backfills any sessions table that predates the ones in 001.
--
-- MariaDB 11.4 accepts ALTER TABLE ... ADD INDEX IF NOT EXISTS,
-- but MySQL 8.0 does not. Both servers list indexes in
-- information_schema.STATISTICS, so each ALTER below is built
-- only when its index is absent and then run as a prepared
-- statement. bin/migrate.php records this file once it applies,
-- so the runner skips it afterwards.

SET @add_idle_expiry_index = (
    SELECT IF(
        COUNT(*) = 0,
        'ALTER TABLE sessions ADD INDEX idx_sessions_idle_expires_at (idle_expires_at)',
        'SET @migration_noop = 1'
    )
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'sessions'
      AND INDEX_NAME = 'idx_sessions_idle_expires_at'
);

PREPARE add_idle_expiry_index FROM @add_idle_expiry_index;
EXECUTE add_idle_expiry_index;
DEALLOCATE PREPARE add_idle_expiry_index;

SET @add_absolute_expiry_index = (
    SELECT IF(
        COUNT(*) = 0,
        'ALTER TABLE sessions ADD INDEX idx_sessions_absolute_expires_at (absolute_expires_at)',
        'SET @migration_noop = 1'
    )
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'sessions'
      AND INDEX_NAME = 'idx_sessions_absolute_expires_at'
);

PREPARE add_absolute_expiry_index FROM @add_absolute_expiry_index;
EXECUTE add_absolute_expiry_index;
DEALLOCATE PREPARE add_absolute_expiry_index;
