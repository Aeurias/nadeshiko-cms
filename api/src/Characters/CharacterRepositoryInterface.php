<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Characters;

/**
 * Read-only character access against acore_characters.
 *
 * Implementations must use prepared statements. This interface
 * never writes to the game database: character creation, edits and
 * deletes stay with the game server.
 */
interface CharacterRepositoryInterface
{
    /**
     * List one account's characters, highest level first with the
     * name as the tie-breaker. Implementations cap the result at
     * 50 rows. An unknown account id gives an empty list.
     *
     * @return list<CharacterRecord>
     */
    public function listByAccountId(int $accountId): array;

    /**
     * List currently online characters for the public landing page,
     * highest level first with the name as tie-breaker. Implementations
     * must reject a limit outside 1 to 200 and a negative offset. The
     * offset lets callers page past rows the bot exclusion lists drop.
     *
     * @return list<CharacterRecord>
     */
    public function listOnline(int $limit, int $offset = 0): array;

    /**
     * List every online character in the same order as listOnline().
     * The map and status surfaces need the whole online set, and one
     * query avoids re-sorting the online rows once per 200-row page.
     *
     * @return list<CharacterRecord>
     */
    public function listOnlineAll(): array;

    /**
     * Find one character by its guid primary key, or null when no
     * character carries that guid.
     */
    public function findByGuid(int $guid): ?CharacterRecord;

    /**
     * List the members of one guild, by guild rank (0, the guild
     * master, first), then highest level, with the name as the
     * tie-breaker. Membership comes from guild_member.
     * An unknown guild id gives an empty list.
     *
     * @return list<CharacterRecord>
     */
    public function guildRoster(int $guildId): array;

    /**
     * Find one character by its exact stored name for a future
     * armory search. Matching is case-insensitive but never a
     * partial match, and null is returned when no character carries
     * that name.
     */
    /**
     * Partial guild-name search for the armory, most members first.
     *
     * @return list<array{guildId: int, name: string, memberCount: int, leaderGuid: int, leaderAccountId: int}>
     */
    public function searchGuildsByName(string $query, int $limit = 10): array;

    /**
     * Guild names for a set of guild ids, keyed by guild id.
     * Ids with no guild row are absent from the result.
     *
     * @param list<int> $guildIds
     *
     * @return array<int, string>
     */
    public function guildNamesByIds(array $guildIds): array;

    public function findByName(string $name): ?CharacterRecord;

    /**
     * List one character's achievements, newest first.
     *
     * The stored character_achievement.date column is an unsigned
     * int of epoch seconds (verified against
     * information_schema), so created_at carries that epoch value
     * as a string for the caller to format for display. Only the
     * achievement id and that date are exposed; there is no
     * achievement name table on this database. Implementations
     * must reject a limit outside 1 to 500.
     *
     * @return list<array{achievement: int, created_at: string}>
     */
    public function listAchievementsByGuid(int $guid, int $limit = 100): array;
}
