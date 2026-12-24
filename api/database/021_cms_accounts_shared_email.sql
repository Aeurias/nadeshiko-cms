-- Copyright (c) 2026 Nadeshiko
-- Licensed under the EUPL.
-- SPDX-License-Identifier: EUPL-1.2
--
-- Allow several verified CMS accounts to share one email address.
-- Run this against wow_cms only, after 004_cms_accounts.sql.
--
-- 004 used to make the generated verified_email column unique, so
-- promoting an address already verified on another account failed
-- silently. The column stays indexed for lookups, without
-- uniqueness. Both servers list indexes in
-- information_schema.STATISTICS, so each statement is built only
-- when its object needs changing and then run as a prepared
-- statement. bin/migrate.php re-executes a file whose checksum
-- changed, so this file is re-runnable.

SET @drop_unique_verified_email = (
    SELECT IF(
        COUNT(*) > 0,
        'ALTER TABLE cms_accounts DROP INDEX uq_cms_accounts_verified_email',
        'SET @migration_noop = 1'
    )
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'cms_accounts'
      AND INDEX_NAME = 'uq_cms_accounts_verified_email'
);

PREPARE drop_unique_verified_email FROM @drop_unique_verified_email;
EXECUTE drop_unique_verified_email;
DEALLOCATE PREPARE drop_unique_verified_email;

SET @add_verified_email_index = (
    SELECT IF(
        COUNT(*) = 0,
        'ALTER TABLE cms_accounts ADD INDEX idx_cms_accounts_verified_email (verified_email)',
        'SET @migration_noop = 1'
    )
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'cms_accounts'
      AND INDEX_NAME = 'idx_cms_accounts_verified_email'
);

PREPARE add_verified_email_index FROM @add_verified_email_index;
EXECUTE add_verified_email_index;
DEALLOCATE PREPARE add_verified_email_index;
