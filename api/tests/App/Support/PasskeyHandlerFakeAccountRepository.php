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
 * In-memory game accounts for the passkey handler tests, keyed
 * by id with a username lookup for interface completeness.
 */
final class PasskeyHandlerFakeAccountRepository implements AccountRepositoryInterface
{
    /**
     * @var array<int, GameAccountRecord>
     */
    public array $records = [];

    private int $nextId = 1;

    public function add(GameAccountRecord $record): void
    {
        $this->records[$record->id] = $record;
        $this->nextId = max($this->nextId, $record->id + 1);
    }

    public function findByUsername(string $canonicalUsername): ?GameAccountRecord
    {
        foreach ($this->records as $record) {
            if ($record->username === $canonicalUsername) {
                return $record;
            }
        }

        return null;
    }

    public function findById(int $accountId): ?GameAccountRecord
    {
        return $this->records[$accountId] ?? null;
    }

    public function createAccount(string $username, string $salt, string $verifier): int
    {
        $id = $this->nextId++;
        $this->records[$id] = new GameAccountRecord(
            id: $id,
            username: $username,
            salt: $salt,
            verifier: $verifier,
        );

        return $id;
    }

    public function saveVerifierIfUnchanged(
        int $accountId,
        string $expectedSalt,
        string $expectedVerifier,
        string $salt,
        string $verifier,
    ): bool {
        $record = $this->findById($accountId);
        if ($record === null || $record->salt !== $expectedSalt || $record->verifier !== $expectedVerifier) {
            return false;
        }

        $this->saveVerifier($accountId, $salt, $verifier);

        return true;
    }

    /**
     * @return list<GameAccountRecord>
     */
    public function searchByUsername(string $partial, int $limit = 20): array
    {
        return [];
    }

    public function saveVerifier(int $accountId, string $salt, string $verifier): void
    {
        $record = $this->records[$accountId] ?? null;
        if ($record === null) {
            return;
        }

        $this->records[$accountId] = new GameAccountRecord(
            id: $record->id,
            username: $record->username,
            salt: $salt,
            verifier: $verifier,
        );
    }

    public function saveEmail(int $accountId, string $email): void
    {
        // Game account records carry no email field: nothing to store.
    }
}
