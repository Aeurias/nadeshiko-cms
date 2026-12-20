-- Copyright (c) 2026 Nadeshiko
-- Licensed under the EUPL.
-- SPDX-License-Identifier: EUPL-1.2
--
-- Local development only. Runs once, when the MariaDB data
-- volume is first initialised.
--
-- Creates the four empty test databases and one dedicated
-- development user. Grants cover these four databases only,
-- never a wildcard. Underscores are escaped as \_ because GRANT
-- treats `_` as a single-character wildcard even inside backticks,
-- so `acore_auth_test` would also match `acoreXauthXtest`.
-- The password below is a placeholder:
-- change it before first use, and change it again afterwards
-- if the data volume already exists (this file will not
-- run again on an initialised volume).

CREATE DATABASE IF NOT EXISTS acore_auth_test
    CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE IF NOT EXISTS acore_characters_test
    CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE IF NOT EXISTS acore_world_test
    CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE IF NOT EXISTS wow_cms
    CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Placeholder password: 'dev-only-change-me'. Change before use.
CREATE USER IF NOT EXISTS 'wow_cms_dev'@'%' IDENTIFIED BY 'dev-only-change-me';

GRANT ALL PRIVILEGES ON `acore\_auth\_test`.* TO 'wow_cms_dev'@'%';
GRANT ALL PRIVILEGES ON `acore\_characters\_test`.* TO 'wow_cms_dev'@'%';
GRANT ALL PRIVILEGES ON `acore\_world\_test`.* TO 'wow_cms_dev'@'%';
GRANT ALL PRIVILEGES ON `wow\_cms`.* TO 'wow_cms_dev'@'%';

FLUSH PRIVILEGES;
