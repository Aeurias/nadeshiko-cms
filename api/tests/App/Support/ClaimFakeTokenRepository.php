<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App\Support;

use App\App\Http\AuthHandlers;
use App\App\Wiring\AuthHandlerDependencies;
use App\App\Wiring\RouteHandlers;
use App\App\Http\AuthPageRenderer;
use App\App\Http\ClaimHandler;
use App\App\Http\HttpSupport;
use App\App\Http\LoginHandler;
use App\App\Http\ProfileSessionResolver;
use App\App\Http\RegisterHandler;
use App\App\Routes;
use App\Auth\AccountRepositoryInterface;
use App\Auth\CmsAccountRecord;
use App\Auth\CmsAccountRepositoryInterface;
use App\Auth\CmsAccountSource;
use App\Auth\GameAccountRecord;
use App\Auth\PasswordPolicy;
use App\Auth\Srp6Verifier;
use App\Auth\TokenPurpose;
use App\Auth\TokenRecord;
use App\Auth\TokenRepositoryInterface;
use App\Auth\TokenService;
use App\Auth\TurnstileVerificationResult;
use App\Auth\TurnstileVerifierInterface;
use App\Mail\EmailTokenLinkFactory;
use App\Mail\MailDeliveryException;
use App\Mail\MailerInterface;
use App\Mail\OutgoingEmail;
use App\Session\CreatedSession;
use App\Session\CsrfService;
use App\Session\SessionRecord;
use App\Session\SessionService;
use App\Tests\Auth\InMemorySessionRepository;
use Closure;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App as SlimApplication;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * In-memory single-use tokens for handler tests.
 */
final class ClaimFakeTokenRepository implements TokenRepositoryInterface
{
    /** @var list<TokenRecord> */
    public array $records = [];

    private int $nextId = 1;

    /** @var Closure(): DateTimeImmutable */
    private readonly Closure $clock;

    /**
     * @param Closure(): DateTimeImmutable $clock
     */
    public function __construct(Closure $clock)
    {
        $this->clock = $clock;
    }

    public function save(
        string $username,
        TokenPurpose $purpose,
        string $tokenHash,
        DateTimeImmutable $expiresAt,
        ?string $email = null,
    ): int {
        $id = $this->nextId++;
        $this->records[] = new TokenRecord($id, $username, $purpose, $tokenHash, ($this->clock)(), $expiresAt);

        return $id;
    }

    public function findActive(
        string $username,
        TokenPurpose $purpose,
        string $tokenHash,
    ): ?TokenRecord {
        $now = ($this->clock)();
        foreach ($this->records as $record) {
            if ($record->username === $username
                && $record->purpose === $purpose
                && hash_equals($record->tokenHash, $tokenHash)
                && $record->consumedAt === null
                && $record->expiresAt > $now) {
                return $record;
            }
        }

        return null;
    }

    public function findActiveByHash(TokenPurpose $purpose, string $tokenHash): ?TokenRecord
    {
        $now = ($this->clock)();
        foreach ($this->records as $record) {
            if ($record->purpose === $purpose
                && hash_equals($record->tokenHash, $tokenHash)
                && $record->consumedAt === null
                && $record->expiresAt > $now) {
                return $record;
            }
        }

        return null;
    }

    public function consume(int $id): bool
    {
        foreach ($this->records as $index => $record) {
            if ($record->id === $id) {
                if ($record->consumedAt !== null) {
                    return false;
                }

                $this->records[$index] = new TokenRecord(
                    $record->id,
                    $record->username,
                    $record->purpose,
                    $record->tokenHash,
                    $record->createdAt,
                    $record->expiresAt,
                    ($this->clock)(),
                );

                return true;
            }
        }

        return false;
    }

    public function replaceActive(
        string $username,
        TokenPurpose $purpose,
        string $tokenHash,
        DateTimeImmutable $expiresAt,
        ?string $email = null,
    ): int {
        $this->deleteActiveForUsername($username, $purpose);

        return $this->save($username, $purpose, $tokenHash, $expiresAt);
    }

    public function deleteActiveForUsername(string $username, TokenPurpose $purpose): void
    {
        $kept = [];
        foreach ($this->records as $record) {
            if ($record->username === $username
                && $record->purpose === $purpose
                && $record->consumedAt === null) {
                continue;
            }

            $kept[] = $record;
        }

        $this->records = $kept;
    }

    public function deleteAllForUsername(string $canonicalUsername): int
    {
        return 0;
    }

    public function countForUsername(string $canonicalUsername): int
    {
        return 0;
    }

    public function deleteExpired(): int
    {
        $now = ($this->clock)();
        $kept = [];
        $deleted = 0;
        foreach ($this->records as $record) {
            if ($record->expiresAt <= $now) {
                $deleted++;
            } else {
                $kept[] = $record;
            }
        }

        $this->records = $kept;

        return $deleted;
    }
}
