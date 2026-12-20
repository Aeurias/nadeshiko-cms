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
use App\Settings\SiteSettingsService;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * One character's armory page.
 *
 * Visibility comes from the 'armory.visibility' plain setting:
 * 'public' needs no session, while 'signed_in' (the default when
 * the setting is absent or no settings service is wired) and
 * 'allowlist' (treated as signed-in for v1) need a live session.
 * A missing character and a bot-excluded character answer with
 * the same 404 in every mode, so existence never leaks. The class
 * and race name maps duplicate ProfileCharactersHandler until the
 * parent dedupe follow-up extracts a shared table.
 */
final class CharacterDetailHandler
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
    ) {
    }

    public function show(ServerRequestInterface $request, ResponseInterface $response, int $guid): ResponseInterface
    {
        if (!$this->isVisible($request)) {
            return HttpSupport::jsonResponse($response, 401, ['error' => 'authentication_required']);
        }

        $character = $this->characters->findByGuid($guid);
        if ($character === null || $this->isBotExcluded($character)) {
            return HttpSupport::jsonResponse($response, 404, ['error' => 'character_not_found']);
        }

        return $this->pages->renderPublicPage($request, $response, 'armory/character.twig', [
            'character' => $this->characterMap($character),
            'guild' => $this->guildSummary($character->guildId),
            'achievements' => $this->achievementMaps($character->guid),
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

    /**
     * @return list<array{achievement: int, created_at: string}>
     */
    private function achievementMaps(int $guid): array
    {
        $maps = [];
        foreach ($this->characters->listAchievementsByGuid($guid, 50) as $achievement) {
            $maps[] = [
                'achievement' => $achievement['achievement'],
                'created_at' => self::formatAchievementDate($achievement['created_at']),
            ];
        }

        return $maps;
    }

    private static function formatAchievementDate(string $createdAt): string
    {
        $value = trim($createdAt);
        if ($value === '') {
            return '';
        }

        if (is_numeric($value)) {
            $epoch = (int) $value;

            return (new DateTimeImmutable('@' . $epoch))
                ->setTimezone(new DateTimeZone('UTC'))
                ->format('Y-m-d H:i:s') . ' UTC';
        }

        try {
            $parsed = new DateTimeImmutable($value, new DateTimeZone('UTC'));
        } catch (Throwable) {
            return $value;
        }

        return $parsed->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s') . ' UTC';
    }

    private function isBotExcluded(CharacterRecord $character): bool
    {
        return $this->bots !== null && $this->bots->isExcluded($character->accountId, $character->guid);
    }

    /**
     * @return array{guid: int, name: string, level: int, class_name: string, race_name: string, gender_label: string, online: bool, total_time_hours: int}
     */
    private function characterMap(CharacterRecord $character): array
    {
        return [
            'guid' => $character->guid,
            'name' => $character->name,
            'level' => $character->level,
            'class_name' => self::CLASS_NAMES[$character->classId] ?? 'Unknown',
            'race_name' => self::RACE_NAMES[$character->raceId] ?? 'Unknown',
            'gender_label' => self::genderLabel($character->gender),
            'online' => $character->online,
            'total_time_hours' => intdiv($character->totalTimeSeconds, 3600),
        ];
    }

    private static function genderLabel(int $gender): string
    {
        return match ($gender) {
            0 => 'Male',
            1 => 'Female',
            default => 'Unknown',
        };
    }

    /**
     * @return null|array{id: int, member_count: int}
     */
    private function guildSummary(?int $guildId): ?array
    {
        if ($guildId === null) {
            return null;
        }

        $members = $this->excludingBots($this->characters->guildRoster($guildId));

        return [
            'id' => $guildId,
            'member_count' => count($members),
        ];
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
