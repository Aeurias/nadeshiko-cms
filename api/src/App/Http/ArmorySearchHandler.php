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
use App\RateLimit\RateLimitScope;
use App\Settings\SiteSettingsService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Armory search by exact character name, with a guild-name
 * fallback when no visible character matches.
 *
 * Visibility comes from the 'armory.visibility' plain setting:
 * 'public' needs no session for the form or the search, while
 * 'signed_in' (the default when the setting is absent or no
 * settings service is wired) and 'allowlist' (treated as
 * signed-in for v1) need a live session. The class and race name
 * maps duplicate ProfileCharactersHandler until the parent
 * dedupe follow-up extracts a shared table. A bot-excluded match
 * reads exactly like a missing character, with the same
 * 'No character found.' message, in every mode.
 */
final class ArmorySearchHandler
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
        private readonly ?HttpSupport $http = null,
    ) {
    }

    public function show(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        if (!$this->isVisible($request)) {
            return HttpSupport::jsonResponse($response, 401, ['error' => 'authentication_required']);
        }

        return $this->renderSearchPage($request, $response, '', null, null);
    }

    public function search(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        if (!$this->isVisible($request)) {
            return HttpSupport::jsonResponse($response, 401, ['error' => 'authentication_required']);
        }

        $queryParams = $request->getQueryParams();
        $rawQuery = $queryParams['q'] ?? '';
        $query = trim(is_string($rawQuery) ? $rawQuery : '');

        if (mb_strlen($query, 'UTF-8') < 3) {
            return $this->renderSearchPage($request, $response, $query, 'Enter at least 3 characters.', null);
        }

        if ($this->http !== null) {
            $identifier = HttpSupport::rateLimitIpIdentifier($this->http->clientIp($request));
            $decision = $this->http->checkRateLimit(RateLimitScope::ArmorySearch->value, $identifier);
            if (!$decision->allowed) {
                return $this->renderSearchPage($request, $response, $query, 'Too many searches. Try again soon.', null);
            }

            $this->http->recordRateLimitFailure(RateLimitScope::ArmorySearch->value, $identifier);
        }

        $character = $this->characters->findByName($query);
        if ($character !== null && !$this->isBotExcluded($character)) {
            return $this->renderSearchPage($request, $response, $query, null, $this->resultMap($character), []);
        }

        // Fetch both exclusion sets once: checking each guild would
        // run the same two lookups per result.
        $excludedAccounts = $this->bots === null ? [] : $this->bots->excludedAccountIdSet();
        $excludedCharacters = $this->bots === null ? [] : $this->bots->excludedCharacterGuidSet();

        $guilds = [];
        foreach ($this->characters->searchGuildsByName($query) as $guild) {
            if (isset($excludedAccounts[$guild['leaderAccountId']])
                || isset($excludedCharacters[$guild['leaderGuid']])) {
                continue;
            }

            $guilds[] = [
                'guild_id' => $guild['guildId'],
                'name' => $guild['name'],
                'member_count' => $guild['memberCount'],
            ];
        }

        if ($guilds === []) {
            return $this->renderSearchPage($request, $response, $query, 'No character found.', null, []);
        }

        return $this->renderSearchPage($request, $response, $query, null, null, $guilds);
    }

    /**
     * @param null|array{guid: int, name: string, level: int, class_name: string, race_name: string, online: bool} $resultCharacter
     * @param list<array{guild_id: int, name: string, member_count: int}> $guildResults
     */
    private function renderSearchPage(
        ServerRequestInterface $request,
        ResponseInterface $response,
        string $query,
        ?string $error,
        ?array $resultCharacter,
        array $guildResults = [],
    ): ResponseInterface {
        return $this->pages->renderPublicPage($request, $response, 'armory/search.twig', [
            'query' => $query,
            'error' => $error,
            'result_character' => $resultCharacter,
            'guild_results' => $guildResults,
        ]);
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

    private function isBotExcluded(CharacterRecord $character): bool
    {
        return $this->bots !== null && $this->bots->isExcluded($character->accountId, $character->guid);
    }

    /**
     * @return array{guid: int, name: string, level: int, class_name: string, race_name: string, online: bool}
     */
    private function resultMap(CharacterRecord $character): array
    {
        return [
            'guid' => $character->guid,
            'name' => $character->name,
            'level' => $character->level,
            'class_name' => self::CLASS_NAMES[$character->classId] ?? 'Unknown',
            'race_name' => self::RACE_NAMES[$character->raceId] ?? 'Unknown',
            'online' => $character->online,
        ];
    }
}
