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
 * In-memory CMS accounts implementing the real interface, with
 * promotion semantics matching the PDO repository contract.
 */
final class ClaimFakeCmsAccountRepository implements CmsAccountRepositoryInterface
{
    /** @var array<int, CmsAccountRecord> */
    public array $byAccountId = [];

    /** @var list<array{accountId: int, source: CmsAccountSource}> */
    public array $ensureCalls = [];

    /** @var list<array{accountId: int, email: string}> */
    public array $pendingSaves = [];

    /** @var list<array{accountId: int, email: string, promoted: bool}> */
    public array $promotions = [];

    private int $nextId = 1;

    public function __construct(
        private readonly DateTimeImmutable $now,
    ) {
    }

    public function findByAccountId(int $accountId): ?CmsAccountRecord
    {
        return $this->byAccountId[$accountId] ?? null;
    }

    public function ensureForAccount(int $accountId, CmsAccountSource $source): CmsAccountRecord
    {
        $this->ensureCalls[] = ['accountId' => $accountId, 'source' => $source];
        $existing = $this->byAccountId[$accountId] ?? null;
        if ($existing !== null) {
            return $existing;
        }

        $record = new CmsAccountRecord(
            id: $this->nextId++,
            accountId: $accountId,
            source: $source,
            email: null,
            pendingEmail: null,
            emailVerifiedAt: null,
            verifiedEmail: null,
            createdAt: $this->now,
            claimedAt: null,
            lastLoginAt: null,
            updatedAt: $this->now,
        );
        $this->byAccountId[$accountId] = $record;

        return $record;
    }

    public function findByVerifiedEmail(string $email): ?CmsAccountRecord
    {
        foreach ($this->byAccountId as $record) {
            if ($record->verifiedEmail === $email) {
                return $record;
            }
        }

        return null;
    }

    public function savePendingEmail(int $accountId, string $email): void
    {
        $this->pendingSaves[] = ['accountId' => $accountId, 'email' => $email];
        $record = $this->byAccountId[$accountId] ?? null;
        if ($record === null) {
            return;
        }

        $this->byAccountId[$accountId] = new CmsAccountRecord(
            id: $record->id,
            accountId: $record->accountId,
            source: $record->source,
            email: $record->email,
            pendingEmail: $email,
            emailVerifiedAt: $record->emailVerifiedAt,
            verifiedEmail: $record->verifiedEmail,
            createdAt: $record->createdAt,
            claimedAt: $record->claimedAt,
            lastLoginAt: $record->lastLoginAt,
            updatedAt: $record->updatedAt,
        );
    }

    public function promoteVerifiedEmail(int $accountId, string $email, DateTimeImmutable $now): bool
    {
        $holder = $this->findByVerifiedEmail($email);
        $record = $this->byAccountId[$accountId] ?? null;
        if ($record === null || ($holder !== null && $holder->accountId !== $accountId)) {
            $this->promotions[] = ['accountId' => $accountId, 'email' => $email, 'promoted' => false];

            return false;
        }

        $this->byAccountId[$accountId] = new CmsAccountRecord(
            id: $record->id,
            accountId: $record->accountId,
            source: $record->source,
            email: $email,
            pendingEmail: null,
            emailVerifiedAt: $now,
            verifiedEmail: $email,
            createdAt: $record->createdAt,
            claimedAt: $record->claimedAt ?? $now,
            lastLoginAt: $record->lastLoginAt,
            updatedAt: $now,
        );
        $this->promotions[] = ['accountId' => $accountId, 'email' => $email, 'promoted' => true];

        return true;
    }

    public function deleteForAccount(int $accountId): void
    {
    }

    public function touchLogin(int $accountId, DateTimeImmutable $now): void
    {
        $record = $this->byAccountId[$accountId] ?? null;
        if ($record !== null) {
            $this->byAccountId[$accountId] = new CmsAccountRecord(
                id: $record->id,
                accountId: $record->accountId,
                source: $record->source,
                email: $record->email,
                pendingEmail: $record->pendingEmail,
                emailVerifiedAt: $record->emailVerifiedAt,
                verifiedEmail: $record->verifiedEmail,
                createdAt: $record->createdAt,
                claimedAt: $record->claimedAt,
                lastLoginAt: $now,
                updatedAt: $now,
            );
        }
    }

    public function clearPendingEmail(int $accountId): void
    {
        $record = $this->byAccountId[$accountId] ?? null;
        if ($record !== null) {
            $this->byAccountId[$accountId] = new CmsAccountRecord(
                id: $record->id,
                accountId: $record->accountId,
                source: $record->source,
                email: $record->email,
                pendingEmail: null,
                emailVerifiedAt: $record->emailVerifiedAt,
                verifiedEmail: $record->verifiedEmail,
                createdAt: $record->createdAt,
                claimedAt: $record->claimedAt,
                lastLoginAt: $record->lastLoginAt,
                updatedAt: $record->updatedAt,
            );
        }
    }
}
