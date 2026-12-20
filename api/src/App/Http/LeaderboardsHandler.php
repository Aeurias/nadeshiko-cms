<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Leaderboard\LeaderboardBuilderService;
use App\Leaderboard\LeaderboardEntryRecord;
use App\Leaderboard\LeaderboardRepositoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Leaderboard boards page, signed-in only for v1.
 *
 * Every entry resolves the session first; a public toggle is a
 * later setting. The handler reads snapshot rows only: it never
 * queries acore_characters, and bot exclusion already happened
 * at snapshot build time. Empty boards render their empty
 * state, never an error.
 */
final class LeaderboardsHandler
{
    public function __construct(
        private readonly ProfileSessionResolver $resolver,
        private readonly LeaderboardRepositoryInterface $boards,
        private readonly AuthPageRenderer $pages,
    ) {
    }

    public function show(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        if ($this->resolver->resolve($request) === null) {
            return HttpSupport::jsonResponse($response, 401, ['error' => 'authentication_required']);
        }

        return $this->pages->renderPublicPage($request, $response, 'boards/boards.twig', [
            'level_entries' => $this->levelMaps(
                $this->boards->listBoard(LeaderboardEntryRecord::BOARD_LEVEL),
            ),
            'achievement_entries' => $this->achievementMaps(
                $this->boards->listBoard(LeaderboardEntryRecord::BOARD_ACHIEVEMENT_COUNT),
            ),
            'raid_entries' => $this->raidMaps(
                $this->boards->listBoard(LeaderboardEntryRecord::BOARD_RAID_PROGRESSION),
            ),
            'guild_entries' => $this->guildMaps(
                $this->boards->listBoard(LeaderboardEntryRecord::BOARD_GUILD_DEPTH),
            ),
        ]);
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
