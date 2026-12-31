<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Characters\RaceClassNames;
use App\Armory\Armory;
use App\Armory\ArmoryCharacterRepositoryInterface;
use App\Armory\ArmoryAchievements;
use App\Armory\ArmoryDbc;
use App\Armory\ArmoryViewerConfig;
use App\App\Http\Support\ArmoryVisibilityGate;
use App\Armory\ArmoryGlyphs;
use App\Armory\ArmoryTalents;
use App\Characters\BotExclusionService;
use App\RateLimit\RateLimitScope;
use App\Settings\SiteSettingsService;
use PDOException;
use RuntimeException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Armory character/talents/achievements pages, ported from the
 * AzerothCore armory. House layout on purpose - the upstream
 * look was rejected on sight, twice. Keep new sections in house
 * style or they will be sent back, however faithful they are.
 */
final class ArmoryCharacterHandler
{
    private readonly ArmoryTalents $talentData;

    private readonly ArmoryVisibilityGate $visibilityGate;

    public function __construct(
        private readonly Armory $armory,
        private readonly ArmoryCharacterRepositoryInterface $queries,
        private readonly ArmoryDbc $dbc,
        private readonly AuthPageRenderer $pages,
        private readonly ?ProfileSessionResolver $resolver = null,
        private readonly ?SiteSettingsService $settings = null,
        private readonly ?BotExclusionService $bots = null,
        private readonly ?HttpSupport $http = null,
        ?ArmoryVisibilityGate $gate = null,
    ) {
        $this->visibilityGate = $gate ?? new ArmoryVisibilityGate($resolver, $settings);
        $this->talentData = new ArmoryTalents($dbc);
    }

    public function character(ServerRequestInterface $request, ResponseInterface $response, int $guid): ResponseInterface
    {
        if (!$this->isVisible($request)) {
            $response = $response->withHeader('Cache-Control', $this->visibilityGate->cacheControl());

            return HttpSupport::jsonResponse($response, 401, ['error' => 'authentication_required']);
        }

        if (($limited = $this->rateLimited($request, $response)) !== null) {
            return $limited;
        }

        $occ = $this->findCharacter($guid);
        if ($occ === null) {
            return HttpSupport::jsonResponse($response, 404, ['error' => 'character_not_found']);
        }

        $response = $response->withHeader('Cache-Control', $this->visibilityGate->cacheControl());

        $equipmentRows = [];
        $equipmentUnavailable = false;
        try {
            $equipmentRows = $this->queries->equipment($guid);
        } catch (PDOException|RuntimeException $error) {
            $equipmentUnavailable = true;
            error_log('nadeshiko-cms: armory equipment unavailable: ' . $error->getMessage());
        }
        $icons = $this->iconMap(array_column($equipmentRows, 'displayInfoId'));

        $equipmentBySlot = [];
        $equipment = [];
        foreach ($equipmentRows as $row) {
            $enchantTokens = explode(' ', (string) ($row['enchantments'] ?? ''));
            $item = [
                'slot' => (int) $row['slot'],
                'itemEntry' => (int) $row['itemEntry'],
                'quality' => (int) ($row['quality'] ?? 0),
                'classId' => (int) $row['classId'],
                'subclassId' => (int) $row['subclassId'],
                'icon' => $icons[(int) $row['displayInfoId']] ?? '',
                'tooltip' => $row['tooltip'] ?? null,
                'gems' => [],
                'enchantments' => [],
                'enchant' => (int) $enchantTokens[0],
                'randomPropertyId' => (int) $row['randomPropertyId'],
            ];
            $equipment[] = $item;
            $equipmentBySlot[$item['slot']] = $item;
        }

        $modelBase = ArmoryViewerConfig::base();

        $scriptMtime = @filemtime(dirname(__DIR__, 3) . '/public/assets/js/wotlk-armory.js');

        return $this->pages->renderPublicPage($request, $response, 'armory/armory-character.twig', [
            ...$this->shared($occ, 'character'),
            'title' => 'Armory - ' . $occ['name'],
            'equipmentBySlot' => $equipmentBySlot,
            'equipmentUnavailable' => $equipmentUnavailable,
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
        $response = $response->withHeader('Cache-Control', $this->visibilityGate->cacheControl());
        if (!$this->isVisible($request)) {
            return HttpSupport::jsonResponse($response, 401, ['error' => 'authentication_required']);
        }

        if (($limited = $this->rateLimited($request, $response)) !== null) {
            return $limited;
        }

        $occ = $this->findCharacter($guid);
        if ($occ === null) {
            return HttpSupport::jsonResponse($response, 404, ['error' => 'character_not_found']);
        }

        $talents = $this->queries->talents($guid);
        $glyphs = (new ArmoryGlyphs($this->dbc, $this->queries))->glyphSpells($guid);

        return $this->pages->renderPublicPage($request, $response, 'armory/armory-talents.twig', [
            ...$this->shared($occ, 'talents'),
            'title' => 'Armory - ' . $occ['name'] . ' - Talents',
            'data' => [
                'talents' => $talents,
            ],
            'talentSpecs' => [$this->talentData->specTrees((int) $occ['class'], $talents[0]), $this->talentData->specTrees((int) $occ['class'], $talents[1])],
            'glyphSpells' => $glyphs,
        ]);
    }

    public function achievements(ServerRequestInterface $request, ResponseInterface $response, int $guid): ResponseInterface
    {
        $response = $response->withHeader('Cache-Control', $this->visibilityGate->cacheControl());
        if (!$this->isVisible($request)) {
            return HttpSupport::jsonResponse($response, 401, ['error' => 'authentication_required']);
        }

        if (($limited = $this->rateLimited($request, $response)) !== null) {
            return $limited;
        }

        $occ = $this->findCharacter($guid);
        if ($occ === null) {
            return HttpSupport::jsonResponse($response, 404, ['error' => 'character_not_found']);
        }

        $data = (new ArmoryAchievements($this->dbc))->build($this->queries->earnedAchievements($guid));

        return $this->pages->renderPublicPage($request, $response, 'armory/armory-achievements.twig', [
            ...$this->shared($occ, 'achievements'),
            'title' => 'Armory - ' . $occ['name'] . ' - Achievements',
            ...$data,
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
        if ($this->bots !== null && isset($character['account']) && $this->bots->isExcludedFor('armory', (int) $character['account'], $guid)) {
            return null;
        }

        return $character;
    }

    private function isVisible(ServerRequestInterface $request): bool
    {
        return $this->visibilityGate->canViewArmory($request);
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
            'race' => RaceClassNames::raceName((int) $character['race']),
            'class' => RaceClassNames::className((int) $character['class']),
            'level' => (int) $character['level'],
            'online' => (int) $character['online'] === 1,
            'timePlayed' => self::timePlayed((int) ($character['totaltime'] ?? 0)),
            'guildLinkable' => $this->visibilityGate->guildPublic(),
            'guild' => $character['guild'],
            'guildId' => isset($character['guildId']) ? (int) $character['guildId'] : null,
            'assetBase' => $this->armory->assetBase,
            'iconBase' => $this->armory->iconBase,
        ];
    }

    /**
     * Seconds played as 'N days N hours' (or 'N hours N minutes'),
     * matching how the old character page showed it.
     */
    private static function timePlayed(int $seconds): string
    {
        $days = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);
        if ($days > 0) {
            return $days . ' days ' . $hours . ' hours';
        }

        return $hours . ' hours ' . intdiv($seconds % 3600, 60) . ' minutes';
    }

    /**
     * @param list<int> $displayInfoIds
     *
     * @return array<int, string>
     */
    private function iconMap(array $displayInfoIds): array
    {
        $icons = [];
        $rows = $this->dbc->rowsById(
            'ItemDisplayInfo_3.3.5_12340.csv',
            ['id', 'inventoryIcon0'],
            array_map('intval', $displayInfoIds),
        );
        foreach ($rows as $id => $row) {
            $icons[$id] = ArmoryTalents::iconName((string) $row['inventoryIcon0']);
        }

        return $icons;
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
}
