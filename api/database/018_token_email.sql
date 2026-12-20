--
-- Copyright (c) 2026 Nadeshiko
-- Licensed under the EUPL.
-- SPDX-License-Identifier: EUPL-1.2
--
-- Bind single-use tokens to the email they were issued for.
-- Forward-only migration for wow_cms; run after 017. Verification
-- promotion refuses when the current pending email differs from
-- this snapshot, so a token mailed to one address can never
-- verify a different address swapped in afterwards.
--
-- MariaDB 11.4 accepts ALTER TABLE ... ADD COLUMN IF NOT EXISTS,
-- but MySQL 8.0 does not, so the ALTER is built only when
-- information_schema says the column is absent and then run as a
-- prepared statement. That keeps the file re-runnable:
-- bin/migrate.php re-executes a file whose checksum changed.

SET @add_token_email = (
    SELECT IF(
        COUNT(*) = 0,
        'ALTER TABLE token_records ADD COLUMN email VARCHAR(254) NULL',
        'SET @migration_noop = 1'
    )
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'token_records'
      AND COLUMN_NAME = 'email'
);

PREPARE add_token_email FROM @add_token_email;
EXECUTE add_token_email;
DEALLOCATE PREPARE add_token_email;
