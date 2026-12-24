-- Copyright (c) 2026 Nadeshiko
-- Licensed under the EUPL.
-- SPDX-License-Identifier: EUPL-1.2
--
-- The bot seed looks rows up by source when it retires entries a
-- source no longer contributes, so source gets its own index.
--
-- MariaDB accepts CREATE INDEX IF NOT EXISTS, but MySQL 8.0 does
-- not. Both servers list indexes in information_schema.STATISTICS,
-- so each ALTER is built only when its index is absent and then run
-- as a prepared statement. That keeps this file re-runnable.

SET @add_bot_excluded_accounts_source_index = (
    SELECT IF(
        COUNT(*) = 0,
        'ALTER TABLE bot_excluded_accounts ADD INDEX idx_bot_excluded_accounts_source (source)',
        'SET @migration_noop = 1'
    )
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'bot_excluded_accounts'
      AND INDEX_NAME = 'idx_bot_excluded_accounts_source'
);

PREPARE add_bot_excluded_accounts_source_index FROM @add_bot_excluded_accounts_source_index;
EXECUTE add_bot_excluded_accounts_source_index;
DEALLOCATE PREPARE add_bot_excluded_accounts_source_index;

SET @add_bot_excluded_characters_source_index = (
    SELECT IF(
        COUNT(*) = 0,
        'ALTER TABLE bot_excluded_characters ADD INDEX idx_bot_excluded_characters_source (source)',
        'SET @migration_noop = 1'
    )
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'bot_excluded_characters'
      AND INDEX_NAME = 'idx_bot_excluded_characters_source'
);

PREPARE add_bot_excluded_characters_source_index FROM @add_bot_excluded_characters_source_index;
EXECUTE add_bot_excluded_characters_source_index;
DEALLOCATE PREPARE add_bot_excluded_characters_source_index;
