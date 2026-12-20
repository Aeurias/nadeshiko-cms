-- Copyright (c) 2026 Nadeshiko
-- Licensed under the EUPL.
-- SPDX-License-Identifier: EUPL-1.2
--
-- Leaderboard snapshots for the wow_cms database.
-- Run this against wow_cms only, after 016.
--
-- One row per (board, character). Boards are rebuilt offline by
-- bin/build-leaderboards.php and read by the boards page: the
-- handler never queries acore_characters at request time.
-- Rebuilding a board deletes that board's rows and inserts the
-- new top 100 inside one transaction, so readers never see a
-- half-built board.
--
-- account_id, guild_id and character_guid are plain copies of
-- acore_auth.account.id, acore_characters.guild_member.guildid
-- and acore_characters.characters.guid. There is deliberately no
-- foreign key to either database: they live in separate databases.
--
-- score is board-specific and documented in
-- App\Leaderboard\LeaderboardBuilderService:
-- - level: level * 1000000000 + capped totaltime seconds,
-- - achievement_count: the achievement row count,
-- - raid_progression and guild_depth: deepest tier rank * 1000.
-- achieved_at is the earliest recorded achievement date that
-- reached the deepest raid tier, or null on boards where that
-- date has no meaning.

CREATE TABLE IF NOT EXISTS leaderboard_snapshots (
    board_key VARCHAR(32) NOT NULL,
    character_guid INT UNSIGNED NOT NULL,
    account_id INT UNSIGNED NOT NULL,
    guild_id INT UNSIGNED NULL,
    character_name VARCHAR(12) NOT NULL,
    score BIGINT UNSIGNED NOT NULL,
    achieved_at DATETIME NULL,
    built_at DATETIME NOT NULL,
    PRIMARY KEY (board_key, character_guid),
    KEY idx_leaderboard_board_score (board_key, score),
    KEY idx_leaderboard_built_at (built_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
