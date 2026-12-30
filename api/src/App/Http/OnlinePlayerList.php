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

/**
 * Maps online characters to the rows the public pages render.
 *
 * Bot filtering follows the Player bots settings for the surface
 * the caller names: the online list by default, or the map or a
 * guild roster. is_bot is set from the operator lists whenever the
 * feature is enabled, so the map can render shown bots fainter
 * than real players. Each row also carries the character identity
 * plus the generated class and race icon URLs, or null when the art
 * is missing. The race icon clamps unknown genders to the neutral
 * icon and falls back to it when the gendered file is absent.
 */
final class OnlinePlayerList
{
    public const int ONLINE_LIMIT = 48;

    /** Page size for collect(); the repository caps a query at 200. */
    public const int PAGE_SIZE = 200;

    private const string WOW_ASSET_PATH = '/assets/img/wow/';

    private readonly string $publicDir;

    /**
     * @var null|array<int, string>
     */
    private ?array $zoneNames = null;

    /**
     * @var null|array<int, true>
     */
    private ?array $botAccountIdSet = null;

    /**
     * @var null|array<int, true>
     */
    private ?array $botGuidSet = null;

    private bool $botSetsLoaded = false;

    /** @var array<string, bool> */
    private array $assetCache = [];

    /** @var null|array<int, string> */
    private static ?array $zoneNamesCache = null;

    private static ?string $zoneNamesCacheDir = null;

    /**
     * @param ?string $publicDir Docroot holding generated client art, resolved from this file when omitted
     * @param ?BotExclusionService $bots Operator bot lists; null keeps every row (tests and unwired pages)
     */
    public function __construct(
        ?string $publicDir = null,
        private readonly ?BotExclusionService $bots = null,
    ) {
        $this->publicDir = $publicDir ?? dirname(__DIR__, 3) . '/public';
    }

    /**
     * @param list<CharacterRecord> $records
     * @param string                $surface Which Player bots surface decides hiding (online, map, guild, ...)
     *
     * @return list<array{guid: int, name: string, level: int, class_id: int, class_name: string, race_id: int, race_name: string, gender: int, faction: string, zone_id: ?int, zone_name: ?string, map_id: ?int, x: ?float, y: ?float, class_icon: ?string, race_icon: ?string, is_bot: bool}>
     */
    public function players(array $records, string $surface = 'online'): array
    {
        $markBots = false;
        if ($this->bots !== null) {
            $markBots = $this->bots->enabled();
            if ($markBots && !$this->botSetsLoaded) {
                $this->botAccountIdSet = $this->bots->excludedAccountIdSet();
                $this->botGuidSet = $this->bots->excludedCharacterGuidSet();
                $this->botSetsLoaded = true;
            }
        }
        $botAccountIds = $markBots ? ($this->botAccountIdSet ?? []) : [];
        $botGuids = $markBots ? ($this->botGuidSet ?? []) : [];
        if ($markBots && $this->bots->hidesBotsOn($surface)) {
            $records = array_values(array_filter(
                $records,
                static fn (CharacterRecord $record): bool => !isset($botAccountIds[$record->accountId])
                    && !isset($botGuids[$record->guid]),
            ));
        }

        $players = [];
        foreach ($records as $record) {
            $players[] = [
                'guid' => $record->guid,
                'name' => $record->name,
                'level' => $record->level,
                'class_id' => $record->classId,
                'class_name' => OnlinePlayerSummary::className($record->classId),
                'race_id' => $record->raceId,
                'race_name' => OnlinePlayerSummary::raceName($record->raceId),
                'gender' => $record->gender,
                'faction' => OnlinePlayerSummary::faction($record->raceId),
                'zone_id' => $record->zoneId,
                'zone_name' => $this->zoneName($record->zoneId),
                'map_id' => $record->mapId,
                'x' => $record->positionX,
                'y' => $record->positionY,
                'class_icon' => $this->classIcon($record->classId),
                'race_icon' => $this->raceIcon($record->raceId, $record->gender),
                'is_bot' => $markBots && (isset($botAccountIds[$record->accountId]) || isset($botGuids[$record->guid])),
            ];
        }

        return $players;
    }

    private function zoneName(?int $zoneId): ?string
    {
        if ($zoneId === null) {
            return null;
        }

        if ($this->zoneNames === null) {
            if (self::$zoneNamesCacheDir === $this->publicDir && self::$zoneNamesCache !== null) {
                $this->zoneNames = self::$zoneNamesCache;
            } else {
                $this->zoneNames = $this->loadZoneNames();
                self::$zoneNamesCache = $this->zoneNames;
                self::$zoneNamesCacheDir = $this->publicDir;
            }
        }

        if (isset($this->zoneNames[$zoneId])) {
            return $this->zoneNames[$zoneId];
        }

        return 'Zone #' . $zoneId;
    }

    /**
     * @return array<int, string>
     */
    private function loadZoneNames(): array
    {
        $path = $this->publicDir . '/assets/data/zone-names.json';
        if (!is_file($path)) {
            return [];
        }

        $decoded = json_decode((string) file_get_contents($path), true);
        if (!is_array($decoded)) {
            return [];
        }

        $names = [];
        foreach ($decoded as $id => $name) {
            $names[(int) $id] = (string) $name;
        }

        return $names;
    }

    /**
     * Collect up to $limit eligible players by paging the online set.
     *
     * The repository orders by level, so excluded bots can fill the
     * first pages completely; filtering after one limited query would
     * leave a real player below them invisible. Pages are fetched
     * until enough eligible rows exist or the online set ends.
     *
     * @param callable(int, int): list<CharacterRecord> $fetchPage Receives (limit, offset)
     *
     * @return list<array{guid: int, name: string, level: int, class_id: int, class_name: string, race_id: int, race_name: string, gender: int, faction: string, zone_id: ?int, zone_name: ?string, map_id: ?int, x: ?float, y: ?float, class_icon: ?string, race_icon: ?string, is_bot: bool}>
     */
    public function collect(callable $fetchPage, int $limit = self::ONLINE_LIMIT, string $surface = 'online'): array
    {
        return $this->pageThrough($fetchPage, $limit, $surface);
    }

    /**
     * Collect every eligible online player by paging the whole online
     * set. The map pages use this: capping the level-ordered pages
     * would drop whole places from the map whenever enough
     * higher-level players are online elsewhere, including real
     * players standing in a city full of low-level bots.
     *
     * @param callable(int, int): list<CharacterRecord> $fetchPage Receives (limit, offset)
     *
     * @return list<array{guid: int, name: string, level: int, class_id: int, class_name: string, race_id: int, race_name: string, gender: int, faction: string, zone_id: ?int, zone_name: ?string, map_id: ?int, x: ?float, y: ?float, class_icon: ?string, race_icon: ?string, is_bot: bool}>
     */
    public function collectAll(callable $fetchPage, string $surface = 'online'): array
    {
        return $this->pageThrough($fetchPage, null, $surface);
    }

    /**
     * @param callable(int, int): list<CharacterRecord> $fetchPage Receives (limit, offset)
     *
     * @return list<array{guid: int, name: string, level: int, class_id: int, class_name: string, race_id: int, race_name: string, gender: int, faction: string, zone_id: ?int, zone_name: ?string, map_id: ?int, x: ?float, y: ?float, class_icon: ?string, race_icon: ?string, is_bot: bool}>
     */
    private function pageThrough(callable $fetchPage, ?int $limit, string $surface): array
    {
        $collected = [];
        $offset = 0;
        while ($limit === null || count($collected) < $limit) {
            $page = $fetchPage(self::PAGE_SIZE, $offset);
            if ($page === []) {
                break;
            }

            $collected = array_merge($collected, $this->players($page, $surface));
            if (count($page) < self::PAGE_SIZE) {
                break;
            }

            $offset += count($page);
        }

        return $limit === null ? $collected : array_slice($collected, 0, $limit);
    }

    private function classIcon(int $classId): ?string
    {
        $path = 'class/' . $classId . '.webp';

        return $this->assetExists($path) ? self::WOW_ASSET_PATH . $path : null;
    }

    private function raceIcon(int $raceId, int $gender): ?string
    {
        $gender = $gender > 1 ? 0 : $gender;
        $path = 'race/' . $raceId . '-' . $gender . '.webp';
        if ($this->assetExists($path)) {
            return self::WOW_ASSET_PATH . $path;
        }

        $fallback = 'race/' . $raceId . '-0.webp';

        return $this->assetExists($fallback) ? self::WOW_ASSET_PATH . $fallback : null;
    }

    private function assetExists(string $path): bool
    {
        if (!array_key_exists($path, $this->assetCache)) {
            $this->assetCache[$path] = is_file($this->publicDir . self::WOW_ASSET_PATH . $path);
        }

        return $this->assetCache[$path];
    }
}
