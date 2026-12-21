<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Characters\CharacterRepositoryInterface;
use App\Leaderboard\LeaderboardBuilderService;
use App\Leaderboard\LeaderboardEntryRecord;
use App\Leaderboard\LeaderboardRepositoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Leaderboard boards page, signed-in only for v1.
 *
 * Every entry resolves the session first; a public toggle is a
 * later setting. Entries come from the snapshot rows alone, and
 * bot exclusion already happened at snapshot build time. Guild
 * names are the one acore_characters read: the snapshot keeps
 * guild ids only, so names are resolved by id when the repository
 * is injected (the template falls back to the id). Empty boards
 * render their empty state, never an error.
 */
final class LeaderboardsHandler
{
    public function __construct(
        private readonly ProfileSessionResolver $resolver,
        private readonly LeaderboardRepositoryInterface $boards,
        private readonly AuthPageRenderer $pages,
        private readonly ?CharacterRepositoryInterface $characters = null,
    ) {
    }

    public function show(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        if ($this->resolver->resolve($request) === null) {
            return HttpSupport::jsonResponse($response, 401, ['error' => 'authentication_required']);
        }

        $levelEntries = $this->boards->listBoard(LeaderboardEntryRecord::BOARD_LEVEL);
        $achievementEntries = $this->boards->listBoard(LeaderboardEntryRecord::BOARD_ACHIEVEMENT_COUNT);
        $raidEntries = $this->boards->listBoard(LeaderboardEntryRecord::BOARD_RAID_PROGRESSION);
        $guildEntries = $this->boards->listBoard(LeaderboardEntryRecord::BOARD_GUILD_DEPTH);

        return $this->pages->renderPublicPage($request, $response, 'boards/boards.twig', [
            'level_entries' => $this->levelMaps($levelEntries),
            'achievement_entries' => $this->achievementMaps($achievementEntries),
            'raid_entries' => $this->raidMaps($raidEntries),
            'guild_entries' => $this->guildMaps($guildEntries),
            'guild_names' => $this->guildNames([$levelEntries, $achievementEntries, $raidEntries, $guildEntries]),
        ]);
    }

    /**
     * Guild names by id, so the boards show names instead of
     * numbers. The snapshot stores ids only, so this is the one
     * acore_characters read the page makes; a missing guild falls
     * back to its id in the template.
     *
     * @param list<list<LeaderboardEntryRecord>> $boards
     *
     * @return array<int, string>
     */
    private function guildNames(array $boards): array
    {
        if ($this->characters === null) {
            return [];
        }

        $ids = [];
        foreach ($boards as $entries) {
            foreach ($entries as $entry) {
                if ($entry->guildId !== null) {
                    $ids[$entry->guildId] = true;
                }
            }
        }

        return $ids === [] ? [] : $this->characters->guildNamesByIds(array_keys($ids));
    }

    /**
     * @param list<LeaderboardEntryRecord> $entries
     * @return list<array{guid: int, name: string, level: int, total_time_hours: int, guild_id: ?int}>
     */
    private function levelMaps(array $entries): array
    {
        $maps = [];
        foreach ($entries as $entry) {
            $maps[] = [
                'guid' => $entry->characterGuid,
                'name' => $entry->characterName,
                'level' => intdiv($entry->score, LeaderboardBuilderService::LEVEL_SCORE_MULTIPLIER),
                'total_time_hours' => intdiv(
                    $entry->score % LeaderboardBuilderService::LEVEL_SCORE_MULTIPLIER,
                    3600,
                ),
                'guild_id' => $entry->guildId,
            ];
        }

        return $maps;
    }

    /**
     * @param list<LeaderboardEntryRecord> $entries
     * @return list<array{guid: int, name: string, achievement_count: int, guild_id: ?int}>
     */
    private function achievementMaps(array $entries): array
    {
        $maps = [];
        foreach ($entries as $entry) {
            $maps[] = [
                'guid' => $entry->characterGuid,
                'name' => $entry->characterName,
                'achievement_count' => $entry->score,
                'guild_id' => $entry->guildId,
            ];
        }

        return $maps;
    }

    /**
     * @param list<LeaderboardEntryRecord> $entries
     * @return list<array{guid: int, name: string, tier_label: string, achieved_at: ?string, guild_id: ?int}>
     */
    private function raidMaps(array $entries): array
    {
        $maps = [];
        foreach ($entries as $entry) {
            $maps[] = [
                'guid' => $entry->characterGuid,
                'name' => $entry->characterName,
                'tier_label' => self::tierLabel($entry->score),
                'achieved_at' => $entry->achievedAt,
                'guild_id' => $entry->guildId,
            ];
        }

        return $maps;
    }

    /**
     * @param list<LeaderboardEntryRecord> $entries
     * @return list<array{guild_id: ?int, guid: int, name: string, tier_label: string, achieved_at: ?string}>
     */
    private function guildMaps(array $entries): array
    {
        $maps = [];
        foreach ($entries as $entry) {
            $maps[] = [
                'guild_id' => $entry->guildId,
                'guid' => $entry->characterGuid,
                'name' => $entry->characterName,
                'tier_label' => self::tierLabel($entry->score),
                'achieved_at' => $entry->achievedAt,
            ];
        }

        return $maps;
    }

    private static function tierLabel(int $score): string
    {
        $tierRank = intdiv($score, LeaderboardBuilderService::RAID_TIER_SCORE_MULTIPLIER);

        return LeaderboardBuilderService::tierNameForRank($tierRank) ?? 'Unknown tier';
    }
}
