<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App\Support;

use App\App\Http\ArmorySearchHandler;
use App\App\Http\AuthPageRenderer;
use App\App\Http\CharacterDetailHandler;
use App\App\Http\GuildViewerHandler;
use App\App\Http\HttpSupport;
use App\App\Http\ProfileSessionResolver;
use App\Auth\TokenService;
use App\Auth\TurnstileVerificationResult;
use App\Auth\TurnstileVerifierInterface;
use App\Characters\BotExclusionRepositoryInterface;
use App\Characters\BotExclusionService;
use App\Characters\CharacterRecord;
use App\Characters\CharacterRepositoryInterface;
use App\Session\CreatedSession;
use App\Settings\SettingsEncryption;
use App\Settings\SiteSettingRecord;
use App\Settings\SiteSettingsRepositoryInterface;
use App\Settings\SiteSettingsService;
use App\Session\CsrfService;
use App\Session\SessionService;
use App\Tests\Auth\InMemorySessionRepository;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;

/**
 * In-memory character store recording the lookups it was asked
 * for, so tests can prove which repository path each handler took.
 */
final class ArmoryFakeCharacterRepository implements CharacterRepositoryInterface
{
    /**
     * @var list<CharacterRecord>
     */
    public array $records = [];

    public ?int $lastFindByGuid = null;

    public ?int $lastGuildRosterId = null;

    public ?string $lastFindByName = null;

    /**
     * @var array<int, list<array{achievement: int, created_at: string}>>
     */
    public array $achievementsByGuid = [];

    public ?int $lastAchievementsGuid = null;

    public ?int $lastAchievementsLimit = null;

    /**
     * @return list<CharacterRecord>
     */
    public function listByAccountId(int $accountId): array
    {
        return array_values(array_filter(
            $this->records,
            static fn (CharacterRecord $record): bool => $record->accountId === $accountId,
        ));
    }

    /**
     * @return list<CharacterRecord>
     */
    public function listOnline(int $limit, int $offset = 0): array
    {
        return [];
    }

    /**
     * @return list<CharacterRecord>
     */
    public function listOnlineAll(): array
    {
        return [];
    }

    public function findByGuid(int $guid): ?CharacterRecord
    {
        $this->lastFindByGuid = $guid;

        foreach ($this->records as $record) {
            if ($record->guid === $guid) {
                return $record;
            }
        }

        return null;
    }

    /**
     * @return list<CharacterRecord>
     */
    public function guildRoster(int $guildId): array
    {
        $this->lastGuildRosterId = $guildId;

        $matching = array_values(array_filter(
            $this->records,
            static fn (CharacterRecord $record): bool => $record->guildId === $guildId,
        ));
        usort(
            $matching,
            static function (CharacterRecord $left, CharacterRecord $right): int {
                $byLevel = $right->level <=> $left->level;

                return $byLevel !== 0 ? $byLevel : strcmp($left->name, $right->name);
            },
        );

        return $matching;
    }

    /**
     * @return list<array{guildId: int, name: string, memberCount: int, leaderGuid: int, leaderAccountId: int}>
     */
    public function searchGuildsByName(string $query, int $limit = 10): array
    {
        return [];
    }

    public function findByName(string $name): ?CharacterRecord
    {
        $this->lastFindByName = $name;

        foreach ($this->records as $record) {
            if (mb_strtolower($record->name, 'UTF-8') === mb_strtolower($name, 'UTF-8')) {
                return $record;
            }
        }

        return null;
    }

    /**
     * @return list<array{achievement: int, created_at: string}>
     */
    public function listAchievementsByGuid(int $guid, int $limit = 100): array
    {
        $this->lastAchievementsGuid = $guid;
        $this->lastAchievementsLimit = $limit;

        return array_slice($this->achievementsByGuid[$guid] ?? [], 0, $limit);
    }

    /**
     * @param list<int> $guildIds
     *
     * @return array<int, string>
     */
    public function guildNamesByIds(array $guildIds): array
    {
        return [];
    }
}
