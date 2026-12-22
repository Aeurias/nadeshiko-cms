<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Armory\Armory;
use App\Armory\ArmoryCharacterQueries;
use App\Armory\ArmoryDbc;
use App\Armory\ArmoryTalents;
use App\Characters\BotExclusionService;
use App\Settings\SiteSettingsService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The armory character pages (character, talents, achievements),
 * ported from the AzerothCore armory.
 */
final class ArmoryCharacterHandler
{
    /**
     * @var array<int, string>
     */
    private const array RACE_NAMES = [
        1 => 'Human', 2 => 'Orc', 3 => 'Dwarf', 4 => 'Night Elf', 5 => 'Undead',
        6 => 'Tauren', 7 => 'Gnome', 8 => 'Troll', 10 => 'Blood Elf', 11 => 'Draenei',
    ];

    /**
     * @var array<int, string>
     */
    private const array CLASS_NAMES = [
        1 => 'Warrior', 2 => 'Paladin', 3 => 'Hunter', 4 => 'Rogue', 5 => 'Priest',
        6 => 'Death Knight', 7 => 'Shaman', 8 => 'Mage', 9 => 'Warlock', 11 => 'Druid',
    ];

    private readonly ArmoryTalents $talentData;

    /**
     * ItemDisplayInfo icons by display id, built once per request.
     *
     * @var null|array<int, string>
     */
    private ?array $displayIcons = null;

    public function __construct(
        private readonly Armory $armory,
        private readonly ArmoryCharacterQueries $queries,
        private readonly ArmoryDbc $dbc,
        private readonly AuthPageRenderer $pages,
        private readonly ?ProfileSessionResolver $resolver = null,
        private readonly ?SiteSettingsService $settings = null,
        private readonly ?BotExclusionService $bots = null,
    ) {
        $this->talentData = new ArmoryTalents($dbc, $queries);
    }

    public function character(ServerRequestInterface $request, ResponseInterface $response, int $guid): ResponseInterface
    {
        if (!$this->isVisible($request)) {
            return HttpSupport::jsonResponse($response, 401, ['error' => 'authentication_required']);
        }

        $occ = $this->findCharacter($guid);
        if ($occ === null) {
            return HttpSupport::jsonResponse($response, 404, ['error' => 'character_not_found']);
        }

        $equipmentBySlot = [];
        $equipment = [];
        foreach ($this->queries->equipment($guid) as $row) {
            $enchantTokens = explode(' ', (string) ($row['enchantments'] ?? ''));
            $item = [
                'slot' => (int) $row['slot'],
                'itemEntry' => (int) $row['itemEntry'],
                'quality' => (int) ($row['quality'] ?? 0),
                'classId' => (int) $row['classId'],
                'subclassId' => (int) $row['subclassId'],
                'icon' => $this->itemIcon((int) $row['displayInfoId']),
                'tooltip' => $row['tooltip'] ?? null,
                'gems' => [],
                'enchantments' => [],
                'enchant' => (int) $enchantTokens[0],
                'randomPropertyId' => (int) $row['randomPropertyId'],
            ];
            $equipment[] = $item;
            $equipmentBySlot[$item['slot']] = $item;
        }

        $modelBase = self::envString('ARMORY_MODEL_BASE', '');
        if ($modelBase === '' && in_array(strtolower(trim((string) getenv('APP_ENV'))), ['local', 'dev'], true)) {
            $modelBase = 'http://127.0.0.1:8090';
        }

        $scriptMtime = @filemtime(dirname(__DIR__, 3) . '/public/assets/js/wotlk-armory.js');

        return $this->pages->renderPublicPage($request, $response, 'armory/armory-character.twig', [
            ...$this->shared($occ, 'character'),
            'title' => 'Armory - ' . $occ['name'],
            'equipmentBySlot' => $equipmentBySlot,
            'stats' => $this->queries->characterStats($guid),
            'viewer' => $modelBase === '' ? null : [
                'base' => $modelBase,
                // Cache-bust on the bundle's mtime: a fixed query string
                // pinned every rebuild to the first cached copy.
                'script' => '/assets/js/wotlk-armory.js?v=' . (string) ($scriptMtime === false ? 1 : $scriptMtime),
                'appearance' => [
                    'race' => (int) $occ['race'],
                    'gender' => (int) $occ['gender'],
                    'classId' => (int) $occ['class'],
                    'skin' => (int) $occ['skin'],
                    'face' => (int) $occ['face'],
                    'hairStyle' => (int) $occ['hairStyle'],
                    'hairColor' => (int) $occ['hairColor'],
                    'facialStyle' => (int) $occ['facialStyle'],
                    'showHelm' => ((int) $occ['playerFlags'] & 0x0400) === 0,
                    'showCloak' => ((int) $occ['playerFlags'] & 0x0800) === 0,
                    'showTabard' => true,
                    'items' => array_map(static fn (array $item): array => ['slot' => $item['slot'], 'itemEntry' => $item['itemEntry'], 'enchant' => $item['enchant']], $equipment),
                ],
            ],
        ]);
    }

    public function talents(ServerRequestInterface $request, ResponseInterface $response, int $guid): ResponseInterface
    {
        if (!$this->isVisible($request)) {
            return HttpSupport::jsonResponse($response, 401, ['error' => 'authentication_required']);
        }

        $occ = $this->findCharacter($guid);
        if ($occ === null) {
            return HttpSupport::jsonResponse($response, 404, ['error' => 'character_not_found']);
        }

        $talents = $this->queries->talents($guid);
        $glyphs = $this->talentData->glyphSpells($guid);

        return $this->pages->renderPublicPage($request, $response, 'armory/armory-talents.twig', [
            ...$this->shared($occ, 'talents'),
            'title' => 'Armory - ' . $occ['name'] . ' - Talents',
            'data' => [
                'talents' => $talents,
                'glyphs' => $glyphs,
            ],
            'talentSpecs' => [$this->talentData->specTrees((int) $occ['class'], $talents[0]), $this->talentData->specTrees((int) $occ['class'], $talents[1])],
            'glyphSpells' => $glyphs,
        ]);
    }

    public function achievements(ServerRequestInterface $request, ResponseInterface $response, int $guid): ResponseInterface
    {
        if (!$this->isVisible($request)) {
            return HttpSupport::jsonResponse($response, 401, ['error' => 'authentication_required']);
        }

        $occ = $this->findCharacter($guid);
        if ($occ === null) {
            return HttpSupport::jsonResponse($response, 404, ['error' => 'character_not_found']);
        }

        $earned = $this->queries->earnedAchievements($guid);
        $spellIcons = [];
        foreach ($this->dbc->rows('SpellIcon_3.3.5_12340.csv', ['id', 'textureFilename']) as $iconRow) {
            $spellIcons[(int) $iconRow['id']] = ArmoryTalents::iconName((string) $iconRow['textureFilename']);
        }

        $titles = [];
        foreach ($this->dbc->rows('Achievement_3.3.5_12340.csv', ['id', 'titleLang0', 'descriptionLang0', 'points', 'category', 'iconId']) as $row) {
            if (isset($earned[(string) $row['id']])) {
                $titles[] = [
                    'id' => (int) $row['id'],
                    'title' => $row['titleLang0'],
                    'description' => $row['descriptionLang0'],
                    'points' => (int) $row['points'],
                    'earned' => $earned[(string) $row['id']],
                    'icon' => $spellIcons[(int) $row['iconId']] ?? '',
                ];
            }
        }
        usort($titles, static fn (array $a, array $b): int => $b['earned'] <=> $a['earned']);

        return $this->pages->renderPublicPage($request, $response, 'armory/armory-achievements.twig', [
            ...$this->shared($occ, 'achievements'),
            'title' => 'Armory - ' . $occ['name'] . ' - Achievements',
            'achievements' => $titles,
            'pointsTotal' => array_sum(array_column($titles, 'points')),
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findCharacter(int $guid): ?array
    {
        if ($guid <= 0) {
            return null;
        }

        $character = $this->queries->find($guid);
        if ($character === null) {
            return null;
        }
        if ($this->bots !== null && isset($character['account']) && $this->bots->isExcluded((int) $character['account'], $guid)) {
            return null;
        }

        return $character;
    }

    private function isVisible(ServerRequestInterface $request): bool
    {
        return $this->armoryVisibility() === 'public'
            || $this->resolver?->resolve($request) !== null;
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
     * @param array<string, mixed> $character
     *
     * @return array<string, mixed>
     */
    private function shared(array $character, string $activeTab): array
    {
        return [
            'activeTab' => $activeTab,
            'realm' => $this->armory->realmName,
            'name' => $character['name'],
            'guid' => (int) $character['guid'],
            'race' => self::RACE_NAMES[(int) $character['race']] ?? 'Unknown',
            'class' => self::CLASS_NAMES[(int) $character['class']] ?? 'Unknown',
            'level' => (int) $character['level'],
            'online' => (int) $character['online'] === 1,
            'guild' => $character['guild'],
            'guildId' => isset($character['guildId']) ? (int) $character['guildId'] : null,
            'assetBase' => $this->armory->assetBase,
            'iconBase' => $this->armory->iconBase,
            'websiteRoot' => $this->armory->assetBase,
        ];
    }

    private function itemIcon(int $displayInfoId): string
    {
        if ($this->displayIcons === null) {
            $this->displayIcons = [];
            foreach ($this->dbc->rows('ItemDisplayInfo_3.3.5_12340.csv', ['id', 'inventoryIcon0']) as $row) {
                $this->displayIcons[(int) $row['id']] = strtolower((string) $row['inventoryIcon0']);
            }
        }

        return $this->displayIcons[$displayInfoId] ?? '';
    }

    private static function envString(string $name, string $default): string
    {
        $value = getenv($name);

        return $value === false || $value === '' ? $default : $value;
    }
}
