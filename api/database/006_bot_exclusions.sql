-- Copyright (c) 2026 Nadeshiko
-- Licensed under the EUPL.
-- SPDX-License-Identifier: EUPL-1.2
--
-- Operator-maintained bot exclusion lists for the wow_cms database.
-- Run this against wow_cms only, after 005.
--
-- These tables hold the operator lists from the bot spike rule:
-- bot accounts and bot characters are excluded from the online
-- count, armory search and leaderboards. The lists are seeded
-- later, outside this migration, from llm_bot_identities,
-- _ahbot_accts and the operator-confirmed playerbot account list.
-- Seeding copies plain account and character ids into these tables;
-- no rows are inserted here.
--
-- Heuristic signals from the spike (username patterns, name pools,
-- character counts, playtime) must never be encoded as runtime
-- rules. Enforcement reads these lists only, at request or board
-- build time, and never joins across databases.
--
-- account_id and guid are plain copies of acore_auth.account.id
-- and acore_characters.characters.guid. There is deliberately no
-- foreign key to either database: they live in separate databases.

CREATE TABLE IF NOT EXISTS bot_excluded_accounts (
    account_id INT UNSIGNED NOT NULL COMMENT 'Plain copy of acore_auth.account.id; no FK across databases',
    source VARCHAR(64) NOT NULL,
    added_by VARCHAR(64) NULL,
    added_at DATETIME NOT NULL,
    PRIMARY KEY (account_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bot_excluded_characters (
    guid INT UNSIGNED NOT NULL COMMENT 'Plain copy of acore_characters.characters.guid; no FK across databases',
    source VARCHAR(64) NOT NULL,
    added_by VARCHAR(64) NULL,
    added_at DATETIME NOT NULL,
    PRIMARY KEY (guid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
