<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App\Support;

use App\App\Http\AuthPageRenderer;
use App\App\Http\FailClosedTurnstileVerifier;
use App\App\Http\HttpSupport;
use App\App\Http\PasskeyHandler;
use App\App\Http\PasskeySecurityEvents;
use App\App\Http\PasskeySignIn;
use App\Auth\AccountRepositoryInterface;
use App\Auth\GameAccountRecord;
use App\Auth\Passkey\PasskeyService;
use App\Auth\SecurityEventRecord;
use App\Auth\SecurityEventRepositoryInterface;
use App\Auth\SecurityEventType;
use App\Auth\TokenService;
use App\Auth\WebsiteBanRecord;
use App\Auth\WebsiteBanRepositoryInterface;
use App\RateLimit\InMemoryRateLimiter;
use App\RateLimit\ProgressiveDelayPolicy;
use App\RateLimit\RateLimitScope;
use App\Session\CreatedSession;
use App\Session\CsrfService;
use App\Session\SessionService;
use App\Tests\Auth\InMemorySessionRepository;
use App\Tests\Auth\Passkey\FakePasskeyChallengeRepository;
use App\Tests\Auth\Passkey\FakePasskeyCredentialRepository;
use Closure;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Slim\App;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;

/**
 * In-memory security events recording every record() call, so
 * tests can prove rejected ceremonies store no success event.
 */
final class PasskeyHandlerFakeSecurityEventRepository implements SecurityEventRepositoryInterface
{
    /**
     * @var list<SecurityEventRecord>
     */
    public array $records = [];

    public bool $fail = false;

    /**
     * @var Closure(): DateTimeImmutable
     */
    private readonly Closure $clock;

    /**
     * @param Closure(): DateTimeImmutable $clock
     */
    public function __construct(Closure $clock)
    {
        $this->clock = $clock;
    }

    public function record(
        ?int $accountId,
        ?string $canonicalUsername,
        SecurityEventType $type,
        ?string $authMethod,
        ?string $ipAddress,
        ?string $userAgent,
    ): int {
        if ($this->fail) {
            throw new RuntimeException('Security event storage unavailable.');
        }

        $id = $this->records === [] ? 1 : max(array_map(
            static fn (SecurityEventRecord $record): int => $record->id,
            $this->records,
        )) + 1;
        $this->records[] = new SecurityEventRecord(
            id: $id,
            accountId: $accountId,
            canonicalUsername: $canonicalUsername,
            eventType: $type,
            authMethod: $authMethod,
            ipAddress: $ipAddress,
            userAgent: $userAgent,
            createdAt: ($this->clock)(),
        );

        return $id;
    }

    /**
     * @return list<SecurityEventRecord>
     */
    public function listForAccount(int $accountId, int $limit = 50, int $offset = 0): array
    {
        $matching = [];
        foreach ($this->records as $record) {
            if ($record->accountId === $accountId) {
                $matching[] = $record;
            }
        }

        return array_slice($matching, $offset, $limit);
    }


    public function listForAccountAfter(
        int $accountId,
        int $limit,
        ?\App\Auth\SecurityEventRecord $cursor = null,
    ): array {
        $rows = [];
        foreach ($this->records as $record) {
            if ($record->accountId !== $accountId) {
                continue;
            }
            if ($cursor !== null) {
                $cmp = $record->createdAt <=> $cursor->createdAt;
                if ($cmp > 0 || ($cmp === 0 && $record->id >= $cursor->id)) {
                    continue;
                }
            }
            $rows[] = $record;
        }
        usort($rows, static fn (\App\Auth\SecurityEventRecord $a, \App\Auth\SecurityEventRecord $b): int => [$b->createdAt, $b->id] <=> [$a->createdAt, $a->id]);

        return array_slice($rows, 0, $limit);
    }

    public function anonymizeForAccount(int $accountId): int
    {
        return 0;
    }

    public function purgeExpired(DateTimeImmutable $before): int
    {
        $kept = [];
        $deleted = 0;
        foreach ($this->records as $record) {
            if ($record->createdAt < $before) {
                $deleted++;
            } else {
                $kept[] = $record;
            }
        }
        $this->records = $kept;

        return $deleted;
    }
}
