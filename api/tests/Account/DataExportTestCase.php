<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Account;

use App\Account\DataExportService;
use App\App\Http\FailClosedTurnstileVerifier;
use App\App\Http\HttpSupport;
use App\App\Http\ProfileDataExportHandler;
use App\App\Http\ProfileSessionResolver;
use App\Auth\CmsAccountRecord;
use App\Auth\CmsAccountSource;
use App\Auth\OAuth\OAuthIdentityRecord;
use App\Auth\Passkey\PasskeyCredentialRecord;
use App\Auth\SecurityEventRecord;
use App\Auth\SecurityEventType;
use App\Characters\CharacterRecord;
use App\Session\CsrfService;
use App\Session\SessionService;
use App\Tests\App\Support\FakeAccountRepository;
use App\Tests\Auth\InMemorySessionRepository;
use App\Tool\ToolAuditRecord;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

abstract class DataExportTestCase extends TestCase
{
    protected FakeAccountRepository $accounts;

    protected ExportFakeCmsAccounts $cmsAccounts;

    protected InMemorySessionRepository $sessionRepository;

    protected SessionService $sessionService;

    protected ExportFakeSecurityEvents $securityEvents;

    protected ExportFakeIdentities $identities;

    protected ExportFakePasskeys $passkeys;

    protected ExportFakeToolAudit $toolAudit;

    protected ExportFakeCharacters $characters;

    protected function setUp(): void
    {
        $this->accounts = new FakeAccountRepository();
        $this->accounts->addAccount(42, 'PlayerOne', 'Password123');

        $this->cmsAccounts = new ExportFakeCmsAccounts();
        $this->securityEvents = new ExportFakeSecurityEvents();
        $this->identities = new ExportFakeIdentities();
        $this->passkeys = new ExportFakePasskeys();
        $this->toolAudit = new ExportFakeToolAudit();
        $this->characters = new ExportFakeCharacters();

        $this->sessionRepository = new InMemorySessionRepository(
            static fn (): DateTimeImmutable => new DateTimeImmutable('2026-12-16 12:00:00 UTC'),
        );
        $this->sessionService = new SessionService(
            $this->sessionRepository,
            static fn (): DateTimeImmutable => new DateTimeImmutable('2026-12-16 12:00:00 UTC'),
        );
    }

    protected function seedAllStores(): void
    {
        $now = new DateTimeImmutable('2026-12-16 12:00:00 UTC');
        $this->cmsAccounts->record = new CmsAccountRecord(
            id: 7,
            accountId: 42,
            source: CmsAccountSource::Registration,
            email: 'player@example.com',
            pendingEmail: null,
            emailVerifiedAt: $now,
            verifiedEmail: 'player@example.com',
            createdAt: $now,
            claimedAt: $now,
            lastLoginAt: $now,
            updatedAt: $now,
        );
        $this->sessionService->create(42, 'password', false, '203.0.113.9', 'DataExportTest/1.0');
        $this->securityEvents->records[] = new SecurityEventRecord(
            id: 1,
            accountId: 42,
            canonicalUsername: 'PLAYERONE',
            eventType: SecurityEventType::LoginSuccess,
            authMethod: 'password',
            ipAddress: '203.0.113.9',
            userAgent: 'DataExportTest/1.0',
            createdAt: $now,
        );
        $this->identities->records[] = new OAuthIdentityRecord(
            id: 3,
            provider: 'google',
            providerUserId: 'sub-42',
            accountId: 42,
            email: 'player@example.com',
            createdAt: $now,
            lastLoginAt: $now,
        );
        $this->passkeys->records[] = new PasskeyCredentialRecord(
            id: 5,
            accountId: 42,
            credentialId: str_repeat("\x01", 32),
            publicKeyCose: 'SECRET-COSE-KEY',
            signCount: 3,
            transports: ['internal'],
            name: 'Laptop key',
            createdAt: $now,
            lastUsedAt: $now,
        );
        $this->toolAudit->records[] = new ToolAuditRecord(
            id: 9,
            actorAccountId: 42,
            tool: 'character.unstuck',
            characterName: 'Playerone',
            itemId: null,
            success: true,
            errorClass: null,
            createdAt: $now,
        );
        $this->characters->records[] = new CharacterRecord(
            guid: 1001,
            accountId: 42,
            name: 'Playerone',
            level: 80,
            classId: 1,
            raceId: 1,
            gender: 0,
            online: false,
            totalTimeSeconds: 3600,
            guildId: null,
            guildRank: null,
        );
    }

    protected function makeService(): DataExportService
    {
        return new DataExportService(
            $this->accounts,
            $this->cmsAccounts,
            $this->sessionRepository,
            $this->securityEvents,
            $this->identities,
            $this->passkeys,
            $this->toolAudit,
            $this->characters,
        );
    }

    protected function makeHandler(): ProfileDataExportHandler
    {
        $csrf = new CsrfService(static fn (): string => 'test-app-key');
        $http = new HttpSupport($csrf, $this->sessionService, new FailClosedTurnstileVerifier());

        return new ProfileDataExportHandler(
            new ProfileSessionResolver($this->sessionService, $http),
            $this->makeService(),
        );
    }

    protected function exportRequest(string $rawToken): \Psr\Http\Message\ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('GET', '/profile/data-export')
            ->withCookieParams([SessionService::COOKIE_NAME => $rawToken]);
    }
}
