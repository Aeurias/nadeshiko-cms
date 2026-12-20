<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Characters\BotExclusionService;
use App\Characters\CharacterRecord;
use App\Characters\CharacterRepositoryInterface;
use App\Leaderboard\LeaderboardBuilderService;
use App\Leaderboard\LeaderboardEntryRecord;
use App\Leaderboard\LeaderboardRepositoryInterface;
use App\Settings\SiteSettingsService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * One guild's roster page.
 *
 * Visibility comes from the 'armory.visibility' plain setting:
 * 'public' needs no session, while 'signed_in' (the default when
 * the setting is absent or no settings service is wired) and
 * 'allowlist' (treated as signed-in for v1) need a live session.
 * Bot-excluded members are filtered out before rendering in
 * every mode, and a guild with no visible members answers 404.
 * The class and race name maps duplicate ProfileCharactersHandler
 * until the parent dedupe follow-up extracts a shared table. The
 * repository has no guild name method yet, so the heading uses
 * the guild id only.
 */
final class GuildViewerHandler
{
    /**
     * @var array<int, string>
     */
    private const array CLASS_NAMES = [
        1 => 'Warrior',
        2 => 'Paladin',
        3 => 'Hunter',
        4 => 'Rogue',
        5 => 'Priest',
        6 => 'Death Knight',
        7 => 'Shaman',
        8 => 'Mage',
        9 => 'Warlock',
        11 => 'Druid',
    ];

    /**
     * @var array<int, string>
     */
    private const array RACE_NAMES = [
        1 => 'Human',
        2 => 'Orc',
        3 => 'Dwarf',
        4 => 'Night Elf',
        5 => 'Undead',
        6 => 'Tauren',
        7 => 'Gnome',
        8 => 'Troll',
        10 => 'Blood Elf',
        11 => 'Draenei',
    ];

    public function __construct(
        private readonly ProfileSessionResolver $resolver,
        private readonly CharacterRepositoryInterface $characters,
        private readonly ?BotExclusionService $bots,
        private readonly AuthPageRenderer $pages,
        private readonly ?SiteSettingsService $settings = null,
        private readonly ?LeaderboardRepositoryInterface $boards = null,
    ) {
    }

    public function show(ServerRequestInterface $request, ResponseInterface $response, int $guildId): ResponseInterface
    {
        if (!$this->isVisible($request)) {
            return HttpSupport::jsonResponse($response, 401, ['error' => 'authentication_required']);
        }

        $members = $this->excludingBots($this->characters->guildRoster($guildId));
        if ($members === []) {
            return HttpSupport::jsonResponse($response, 404, ['error' => 'guild_not_found']);
        }

        $memberMaps = [];
        foreach ($members as $member) {
            $memberMaps[] = [
                'guid' => $member->guid,
                'name' => $member->name,
                'level' => $member->level,
                'class_name' => self::CLASS_NAMES[$member->classId] ?? 'Unknown',
                'race_name' => self::RACE_NAMES[$member->raceId] ?? 'Unknown',
                'online' => $member->online,
                'guild_rank' => $member->guildRank,
            ];
        }

        return $this->pages->renderPublicPage($request, $response, 'armory/guild.twig', [
            'guild_id' => $guildId,
            'members' => $memberMaps,
            'guild_depth' => $this->guildDepth($guildId),
        ]);
    }

    /**
     * Current-member raid depth from the guild_depth snapshot:
     * the deepest tier any current member holds, labelled with
     * the tier the snapshot recorded. Membership at achievement
     * time is not recorded, so this never claims historical
     * guild clears. Null when no snapshot row (or no boards
     * repository) exists for this guild.
     *
     * @return null|array{tier_name: string, character_name: string, achieved_at: ?string}
     */
    private function guildDepth(int $guildId): ?array
    {
        if ($this->boards === null) {
            return null;
        }

        foreach ($this->boards->listBoard(LeaderboardEntryRecord::BOARD_GUILD_DEPTH, 100) as $entry) {
            if ($entry->guildId !== $guildId) {
                continue;
            }

            $tierRank = intdiv($entry->score, LeaderboardBuilderService::RAID_TIER_SCORE_MULTIPLIER);

            return [
                'tier_name' => LeaderboardBuilderService::tierNameForRank($tierRank) ?? ('Tier ' . $tierRank),
                'character_name' => $entry->characterName,
                'achieved_at' => $entry->achievedAt === null ? null : $entry->achievedAt . ' UTC',
            ];
        }

        return null;
    }

    private function isVisible(ServerRequestInterface $request): bool
    {
        return $this->armoryVisibility() === 'public'
            || $this->resolver->resolve($request) !== null;
    }

    private function armoryVisibility(): string
    {
        if ($this->settings === null) {
            return 'signed_in';
        }

        $visibility = $this->settings->getPlain('armory.visibility', 'signed_in');

        return $visibility === 'public' ? 'public' : 'signed_in';
    }

    /**
     * @param list<CharacterRecord> $records
     * @return list<CharacterRecord>
     */
    private function excludingBots(array $records): array
    {
        if ($this->bots === null) {
            return $records;
        }

        $excludedAccountIds = $this->bots->excludedAccountIdSet();
        $excludedGuids = $this->bots->excludedCharacterGuidSet();

        return array_values(array_filter(
            $records,
            static fn (CharacterRecord $record): bool => !isset($excludedAccountIds[$record->accountId])
                && !isset($excludedGuids[$record->guid]),
        ));
    }
}
