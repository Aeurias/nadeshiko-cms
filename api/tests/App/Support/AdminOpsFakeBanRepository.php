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

final class AdminOpsFakeBanRepository implements WebsiteBanRepositoryInterface
{
    /**
     * @var array<int, WebsiteBanRecord>
     */
    private array $byAccountId = [];

    public function ban(
        int $accountId,
        ?string $reason,
        int $bannedBy,
        DateTimeImmutable $now,
        ?DateTimeImmutable $expiresAt,
    ): void {
        $this->byAccountId[$accountId] = new WebsiteBanRecord(
            $accountId,
            $reason,
            $bannedBy,
            $now,
            $expiresAt,
        );
    }

    public function unban(int $accountId): void
    {
        unset($this->byAccountId[$accountId]);
    }

    public function find(int $accountId): ?WebsiteBanRecord
    {
        return $this->byAccountId[$accountId] ?? null;
    }

    public function isBanned(int $accountId, DateTimeImmutable $now): bool
    {
        $record = $this->find($accountId);

        return $record !== null && $record->isActiveAt($now);
    }

    /**
     * @return list<WebsiteBanRecord>
     */
    public function listActive(DateTimeImmutable $now, int $limit = 50): array
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('Website ban listing limit must be positive.');
        }

        $active = [];
        foreach ($this->byAccountId as $record) {
            if ($record->isActiveAt($now)) {
                $active[] = $record;
            }
        }

        usort(
            $active,
            static fn (WebsiteBanRecord $left, WebsiteBanRecord $right): int => $right->bannedAt <=> $left->bannedAt,
        );

        return array_slice($active, 0, $limit);
    }
}
