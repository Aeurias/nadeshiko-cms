-- Copyright (c) 2026 Nadeshiko
-- Licensed under the EUPL.
-- SPDX-License-Identifier: EUPL-1.2
--
-- Claim-gate flag for wow_cms sessions. Run this against wow_cms
-- only, after 001_identities.sql.
--
-- claim_restricted marks a session that must complete a claim
-- check before it may use restricted actions. The column is
-- NOT NULL with DEFAULT 1, so every session that already exists
-- when this migration runs starts out restricted: the migration
-- fails closed rather than silently granting an existing session
-- the unrestricted state. New sessions get the flag from
-- application code at creation time.
--
-- MariaDB 11.4 accepts ALTER TABLE ... ADD COLUMN IF NOT EXISTS,
-- but MySQL 8.0 does not, so the ALTER is built only when
-- information_schema says the column is absent and then run as a
-- prepared statement. That keeps the file re-runnable:
-- bin/migrate.php re-executes a file whose checksum changed.

SET @add_claim_restricted = (
    SELECT IF(
        COUNT(*) = 0,
        'ALTER TABLE sessions ADD COLUMN claim_restricted TINYINT(1) NOT NULL DEFAULT 1',
        'SET @migration_noop = 1'
    )
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'sessions'
      AND COLUMN_NAME = 'claim_restricted'
);

PREPARE add_claim_restricted FROM @add_claim_restricted;
EXECUTE add_claim_restricted;
DEALLOCATE PREPARE add_claim_restricted;
