-- Copyright (c) 2026 Nadeshiko
-- Licensed under the EUPL.
-- SPDX-License-Identifier: EUPL-1.2
--
-- SYNTHETIC FIXTURE. Local development only. Never run this file
-- against a live database.
--
-- Zero-dump fixtures so a fresh clone works without private
-- AzerothCore dumps. This file runs through docker-entrypoint-
-- initdb.d on a fresh MariaDB volume only. On an initialised
-- volume it does not run again, so scripts/seed-local-fixtures.ps1
-- applies this same file on demand.
--
-- Re-runs are safe by design. CREATE TABLE IF NOT EXISTS is a
-- no-op on an imported dump, where the real tables already exist.
-- The seed inserts use ON DUPLICATE KEY and INSERT IGNORE, so a
-- second run changes no rows and never overwrites existing data.
--
-- Ground truth: DESCRIBE and SHOW CREATE TABLE of the local
-- MariaDB 11.4 test copies (acore_auth_test.account,
-- acore_auth_test.account_access, acore_characters_test.characters,
-- acore_characters_test.guild and acore_characters_test.guild_member).
-- Types, defaults and keys below match that output for every column
-- that is included.
--
-- Deliberate divergences from the full imported schemas:
-- - Only the columns needed by the codebase and these fixtures
--   are created. Code that needs the other imported columns still
--   needs a real dump import.
-- - characters has no id and no guildid column. The live primary
--   key is guid, and the live table has no guildid column at all.
--   Guild membership is not stored on characters in the live
--   schema, so this fixture does not invent one.
-- - characters.guid is a plain primary key with default 0, as in
--   the live schema. It is not auto-increment there, so the seed
--   rows below carry explicit guid values.
-- - characters.taximask and characters.innTriggerId are included
--   even though they sit outside the minimal fixture's short list. Both are
--   NOT NULL with no default in the live schema, so the seed
--   insert must name them explicitly to run unchanged against
--   both this minimal schema and an imported schema.
-- - guild keeps only the columns the guild search reads. The live
--   table also holds emblem, info, motd, createdate and BankMoney,
--   all with defaults, so the seed below never needs them.
-- - guild_member keeps the live keys because they carry meaning:
--   the unique guid key makes one character belong to one guild,
--   and the guildid keys serve roster and member-count reads.
--   pnote and offnote are omitted: nothing in the codebase reads
--   them and the live schema defaults them to ''.
-- - account_access omits the live comment column. Nothing reads
--   it, it is nullable, and the repository selects only id.
--   The composite primary key (id, RealmID) is kept because one
--   account can hold a separate grant per realm.

CREATE DATABASE IF NOT EXISTS acore_auth_test
    CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE IF NOT EXISTS acore_characters_test
    CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Minimal account table. salt and verifier are the only columns
-- the code must always supply. Every other NOT NULL column here
-- carries the live default, so inserting only username, salt and
-- verifier (as PdoAccountRepository::createAccount does) works.
CREATE TABLE IF NOT EXISTS acore_auth_test.account (
    id int(10) unsigned NOT NULL AUTO_INCREMENT,
    username varchar(32) NOT NULL DEFAULT '',
    salt binary(32) NOT NULL,
    verifier binary(32) NOT NULL,
    email varchar(255) NOT NULL DEFAULT '',
    reg_mail varchar(255) NOT NULL DEFAULT '',
    joindate timestamp NOT NULL DEFAULT current_timestamp(),
    last_ip varchar(15) NOT NULL DEFAULT '127.0.0.1',
    expansion tinyint(3) unsigned NOT NULL DEFAULT 2,
    PRIMARY KEY (id),
    UNIQUE KEY username (username)
) ENGINE=InnoDB;

-- Minimal account_access table. One row per account and realm
-- grant. gmlevel 0 is a player, any value above 0 is staff, which
-- is the only distinction PdoStaffAccountRepository reads.
CREATE TABLE IF NOT EXISTS acore_auth_test.account_access (
    id int(10) unsigned NOT NULL,
    gmlevel tinyint(3) unsigned NOT NULL,
    RealmID int(11) NOT NULL DEFAULT -1,
    PRIMARY KEY (id, RealmID)
) ENGINE=InnoDB;

-- Minimal characters table, in live column order where practical.
CREATE TABLE IF NOT EXISTS acore_characters_test.characters (
    guid int(10) unsigned NOT NULL DEFAULT 0,
    account int(10) unsigned NOT NULL DEFAULT 0,
    name varchar(12) NOT NULL,
    race tinyint(3) unsigned NOT NULL DEFAULT 0,
    class tinyint(3) unsigned NOT NULL DEFAULT 0,
    gender tinyint(3) unsigned NOT NULL DEFAULT 0,
    level tinyint(3) unsigned NOT NULL DEFAULT 0,
    taximask text NOT NULL DEFAULT (''),
    online tinyint(3) unsigned NOT NULL DEFAULT 0,
    zone int(10) unsigned NOT NULL DEFAULT 0,
    totaltime int(10) unsigned NOT NULL DEFAULT 0,
    at_login smallint(5) unsigned NOT NULL DEFAULT 0,
    innTriggerId int(10) unsigned NOT NULL DEFAULT 0,
    PRIMARY KEY (guid),
    KEY account (account),
    KEY name (name),
    KEY online (online)
) ENGINE=InnoDB;

-- Minimal guild table. The guild search reads the id, name and
-- leader guid, and joins members through guild_member.
CREATE TABLE IF NOT EXISTS acore_characters_test.guild (
    guildid int(10) unsigned NOT NULL DEFAULT 0,
    name varchar(24) NOT NULL DEFAULT '',
    leaderguid int(10) unsigned NOT NULL DEFAULT 0,
    PRIMARY KEY (guildid)
) ENGINE=InnoDB;

-- Minimal guild_member table. The unique guid key matches the live
-- schema: one character joins at most one guild.
CREATE TABLE IF NOT EXISTS acore_characters_test.guild_member (
    guildid int(10) unsigned NOT NULL,
    guid int(10) unsigned NOT NULL,
    rank tinyint(3) unsigned NOT NULL,
    UNIQUE KEY guid_key (guid),
    KEY guildid_key (guildid),
    KEY guildid_rank_key (guildid, rank)
) ENGINE=InnoDB;

-- Minimal guild_rank table, holding the per-guild rank names the
-- roster page shows.
CREATE TABLE IF NOT EXISTS acore_characters_test.guild_rank (
    guildid int(10) unsigned NOT NULL,
    rid tinyint(3) unsigned NOT NULL,
    rname varchar(255) NOT NULL DEFAULT '',
    PRIMARY KEY (guildid, rid)
) ENGINE=InnoDB;

-- SYNTHETIC FIXTURE account. The salt is the recognisable byte
-- sequence 00 to 1f on purpose, so nobody mistakes it for copied
-- production material. The verifier was computed with
-- App\Auth\Srp6Verifier::createVerifier for the synthetic
-- password named in the integration test, and cross-checked
-- against the Python spike maths in spikes/srp6/. This password
-- protects nothing outside local test databases.
--
-- ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id) leaves an
-- existing row untouched and still reports its id, so the
-- character rows below attach to the fixture account whether it
-- was just created or already existed.
INSERT INTO acore_auth_test.account (
    username, salt, verifier, email, reg_mail, last_ip, expansion
) VALUES (
    'fixture_user',
    X'000102030405060708090a0b0c0d0e0f101112131415161718191a1b1c1d1e1f',
    X'787ebd083aae35e13f7bfc9309b17a62f1491ded7230ea1b8ebb01908c0a8070',
    'fixture_user@example.invalid',
    'fixture_user@example.invalid',
    '127.0.0.1',
    2
)
ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id);

SET @fixture_account_id = LAST_INSERT_ID();

-- SYNTHETIC FIXTURE account_access. gmlevel 0 marks a player, so
-- the fixture account never counts as staff. INSERT IGNORE leaves
-- any existing grant untouched on a re-run.
INSERT IGNORE INTO acore_auth_test.account_access (id, gmlevel, RealmID)
VALUES (@fixture_account_id, 0, -1);

-- SYNTHETIC FIXTURE characters, owned by the fixture account.
-- One character is online, so online-state queries have a row to
-- find. INSERT IGNORE keeps re-runs and any pre-existing row with
-- the same guid untouched.
INSERT IGNORE INTO acore_characters_test.characters (
    guid, account, name, race, class, gender, level,
    taximask, online, totaltime, innTriggerId
) VALUES
(
    900001, @fixture_account_id, 'Fixtureone', 1, 1, 0, 80,
    '', 1, 3600, 0
),
(
    900002, @fixture_account_id, 'Fixturetwo', 2, 4, 1, 10,
    '', 0, 600, 0
);

-- Minimal mailbox and recovery tables. The mail and item tools list
-- returnable mail and recoverable items per character, so the schema
-- must match the columns those lists read.
CREATE TABLE IF NOT EXISTS acore_characters_test.mail (
    id int(10) unsigned NOT NULL DEFAULT 0,
    messageType tinyint(3) unsigned NOT NULL DEFAULT 0,
    stationery tinyint(3) unsigned NOT NULL DEFAULT 41,
    mailTemplateId smallint(6) unsigned NOT NULL DEFAULT 0,
    sender int(10) unsigned NOT NULL DEFAULT 0,
    receiver int(10) unsigned NOT NULL DEFAULT 0,
    subject longtext DEFAULT NULL,
    body longtext DEFAULT NULL,
    has_items tinyint(3) unsigned NOT NULL DEFAULT 0,
    expire_time int(10) unsigned NOT NULL DEFAULT 0,
    deliver_time int(10) unsigned NOT NULL DEFAULT 0,
    money int(10) unsigned NOT NULL DEFAULT 0,
    cod int(10) unsigned NOT NULL DEFAULT 0,
    checked tinyint(3) unsigned NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_receiver (receiver)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS acore_characters_test.mail_items (
    mail_id int(10) unsigned NOT NULL DEFAULT 0,
    item_guid int(10) unsigned NOT NULL DEFAULT 0,
    receiver int(10) unsigned NOT NULL DEFAULT 0,
    PRIMARY KEY (item_guid),
    KEY idx_receiver (receiver),
    KEY idx_mail_id (mail_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS acore_characters_test.recovery_item (
    Id int(10) unsigned NOT NULL AUTO_INCREMENT,
    Guid int(10) unsigned NOT NULL DEFAULT 0,
    ItemEntry int(10) unsigned NOT NULL DEFAULT 0,
    Count int(10) unsigned NOT NULL DEFAULT 1,
    DeleteDate int(10) unsigned DEFAULT NULL,
    PRIMARY KEY (Id),
    KEY idx_guid (Guid)
) ENGINE=InnoDB;

-- SYNTHETIC FIXTURE guild with both fixture characters as members.
-- The ids sit in the same reserved 900000 range as the fixture
-- characters, so they cannot collide with real realm data.
INSERT IGNORE INTO acore_characters_test.guild (guildid, name, leaderguid)
VALUES (900001, 'Fixture Guild', 900001);

INSERT IGNORE INTO acore_characters_test.guild_member (guildid, guid, rank)
VALUES
    (900001, 900001, 0),
    (900001, 900002, 4);

INSERT IGNORE INTO acore_characters_test.guild_rank (guildid, rid, rname)
VALUES
    (900001, 0, 'Guild Master'),
    (900001, 4, 'Member');
