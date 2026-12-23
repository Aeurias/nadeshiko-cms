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
use App\App\Http\Support\ArmoryVisibilityGate;
use App\Leaderboard\LeaderboardRepositoryInterface;
use App\RateLimit\RateLimitScope;
use App\Settings\SiteSettingsService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * One guild's roster page.
 *
 * Visibility comes from the 'armory.visibility' plain setting:
 * 'public' needs no session, while 'signed_in' (the default when
 * the setting is absent or no settings service is wired) and
 * 'allowlist' (treated as signed-in for v1) need a live session,
 * set per page with the armory.guild_visibility admin setting.
 * Guild members are listed as the game shows them, bots included:
 * a guild is a social list, not an online count. An unknown guild
 * answers 404. Visibility goes through ArmoryVisibilityGate.
 */
final class GuildViewerHandler
{
    public function __construct(
        private readonly ProfileSessionResolver $resolver,
        private readonly CharacterRepositoryInterface $characters,
        private readonly AuthPageRenderer $pages,
        private readonly ?SiteSettingsService $settings = null,
        private readonly ?LeaderboardRepositoryInterface $boards = null,
        private readonly OnlinePlayerList $players = new OnlinePlayerList(),
        private readonly ?HttpSupport $http = null,
        ?ArmoryVisibilityGate $gate = null,
    ) {
        $this->visibilityGate = $gate ?? new ArmoryVisibilityGate($resolver, $settings);
    }

    private readonly ArmoryVisibilityGate $visibilityGate;

    public function show(ServerRequestInterface $request, ResponseInterface $response, int $guildId): ResponseInterface
    {
        $response = $response->withHeader('Cache-Control', 'private, no-store');
        if (!$this->isVisible($request)) {
            return HttpSupport::jsonResponse($response, 401, ['error' => 'authentication_required']);
        }

        if (($limited = $this->rateLimited($request, $response)) !== null) {
            return $limited;
        }

        $members = $this->characters->guildRoster($guildId);
        if ($members === []) {
            return HttpSupport::jsonResponse($response, 404, ['error' => 'guild_not_found']);
        }

        $details = [];
        foreach ($members as $member) {
            $details[$member->guid] = [
                'online' => $member->online,
                'guild_rank' => $member->guildRank,
                'guild_rank_name' => $member->guildRankName
                    ?? ($member->guildRank === 0 ? 'Guild Master' : ($member->guildRank === null ? null : 'Rank ' . $member->guildRank)),
            ];
        }

        $memberMaps = [];
        // Guild rosters pass filterBots: false because a guild is a
        // social list, and bot lists have wrongly marked real
        // members (including a guild leader) before.
        foreach ($this->players->players($members, false) as $player) {
            $memberMaps[] = $player + ($details[$player['guid']] ?? ['online' => false, 'guild_rank' => null]);
        }

        return $this->pages->renderPublicPage($request, $response, 'armory/guild.twig', [
            'guild_id' => $guildId,
            'guild_name' => $this->characters->guildNamesByIds([$guildId])[$guildId] ?? null,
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

    private function rateLimited(ServerRequestInterface $request, ResponseInterface $response): ?ResponseInterface
    {
        if ($this->http === null) {
            return null;
        }

        $identifier = HttpSupport::rateLimitIpIdentifier($this->http->clientIp($request));
        $decision = $this->http->checkRateLimit(RateLimitScope::ArmoryView->value, $identifier);
        if (!$decision->allowed) {
            return HttpSupport::rateLimitedResponse($response, $decision->retryAfterSeconds);
        }

        $this->http->recordRateLimitFailure(RateLimitScope::ArmoryView->value, $identifier);

        return null;
    }

    private function isVisible(ServerRequestInterface $request): bool
    {
        return $this->visibilityGate->canViewGuild($request);
    }
}
