<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App\Support;

use App\App\Http\AdminOpsHandler;
use App\App\Http\HttpSupport;
use App\App\Http\ProfileSessionResolver;
use App\Auth\AdminAccountRepositoryInterface;
use App\Auth\TokenPurpose;
use App\Auth\TokenService;
use App\Auth\WebsiteBanRecord;
use App\Auth\WebsiteBanRepositoryInterface;
use App\Characters\CharacterRecord;
use App\Characters\CharacterRepositoryInterface;
use App\Mail\EmailTokenLinkFactory;
use App\RateLimit\InMemoryRateLimiter;
use App\RateLimit\RateLimiterInterface;
use App\Session\CreatedSession;
use App\Session\CsrfService;
use App\Session\SessionService;
use App\Tests\Auth\InMemorySessionRepository;
use App\Tool\CharacterDumpTool;
use App\Tool\SoapCommandExecutorInterface;
use App\Tool\SoapGateway;
use App\Tool\ToolAuditRecord;
use App\Tool\ToolAuditRepositoryInterface;
use App\Tool\ToolCommandException;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

final class AdminOpsFakeCharacterRepository implements CharacterRepositoryInterface
{
    /**
     * @var array<string, CharacterRecord>
     */
    private array $byName = [];

    public function add(CharacterRecord $character): void
    {
        $this->byName[mb_strtolower($character->name, 'UTF-8')] = $character;
    }

    /**
     * @return list<CharacterRecord>
     */
    public function listByAccountId(int $accountId): array
    {
        return array_values(array_filter(
            $this->byName,
            static fn (CharacterRecord $character): bool => $character->accountId === $accountId,
        ));
    }

    /**
     * @return list<CharacterRecord>
     */
    public function listOnline(int $limit, int $offset = 0): array
    {
        return [];
    }

    public function listOnlineAll(): array
    {
        return [];
    }

    public function findByGuid(int $guid): ?CharacterRecord
    {
        foreach ($this->byName as $character) {
            if ($character->guid === $guid) {
                return $character;
            }
        }

        return null;
    }

    /**
     * @return list<CharacterRecord>
     */
    public function guildRoster(int $guildId): array
    {
        return array_values(array_filter(
            $this->byName,
            static fn (CharacterRecord $character): bool => $character->guildId === $guildId,
        ));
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
        return $this->byName[mb_strtolower($name, 'UTF-8')] ?? null;
    }

    /**
     * @return list<array{achievement: int, created_at: string}>
     */
    public function listAchievementsByGuid(int $guid, int $limit = 100): array
    {
        return [];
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
