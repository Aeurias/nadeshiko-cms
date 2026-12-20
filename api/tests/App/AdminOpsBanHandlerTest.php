<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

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
use App\Tests\App\Support\AdminOpsHandlerTestCase;
use App\Tests\App\Support\AdminOpsFakeAdminRepository;
use App\Tests\App\Support\AdminOpsFakeBanRepository;
use App\Tests\App\Support\AdminOpsFakeCharacterRepository;
use App\Tests\App\Support\AdminOpsFakeSoapExecutor;
use App\Tests\App\Support\AdminOpsFakeToolAuditRepository;

final class AdminOpsBanHandlerTest extends AdminOpsHandlerTestCase
{
    public function testBanRequiresAuthentication(): void
    {
        $response = $this->makeHandler()->ban(
            $this->postRequest([], ['account_id' => (string) self::TARGET_ID]),
            $this->response(),
        );

        self::assertSame(401, $response->getStatusCode());
        self::assertSame(['error' => 'authentication_required'], $this->jsonBody($response));
        self::assertNull($this->bans->find(self::TARGET_ID));
    }

    public function testBanRequiresAdmin(): void
    {
        $targetSession = $this->sessionService->create(self::TARGET_ID, 'password');

        $response = $this->makeHandler()->ban(
            $this->postRequest($this->sessionCookies($targetSession), ['account_id' => (string) self::TARGET_ID]),
            $this->response(),
        );

        self::assertSame(403, $response->getStatusCode());
        self::assertSame(['error' => 'admin_required'], $this->jsonBody($response));
        self::assertNull($this->bans->find(self::TARGET_ID));
    }

    public function testBanRefusesSelfBan(): void
    {
        $response = $this->makeHandler()->ban(
            $this->postAs($this->adminSession(), ['account_id' => (string) self::ADMIN_ID]),
            $this->response(),
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(['error' => 'invalid_account'], $this->jsonBody($response));
        self::assertNull($this->bans->find(self::ADMIN_ID));
    }

    public function testBanStoresRecordAndRevokesTargetSessions(): void
    {
        $adminSession = $this->adminSession();
        $targetOne = $this->sessionService->create(self::TARGET_ID, 'password');
        $targetTwo = $this->sessionService->create(self::TARGET_ID, 'password');
        self::assertSame(3, $this->sessionRepository->count());

        $response = $this->makeHandler()->ban(
            $this->postAs($adminSession, [
                'account_id' => (string) self::TARGET_ID,
                'reason' => '  spam behaviour  ',
            ]),
            $this->response(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['status' => 'ok'], $this->jsonBody($response));

        $record = $this->bans->find(self::TARGET_ID);
        self::assertNotNull($record);
        self::assertSame('spam behaviour', $record->reason);
        self::assertSame(self::ADMIN_ID, $record->bannedBy);
        self::assertSame($this->now->format('Y-m-d H:i:s'), $record->bannedAt->format('Y-m-d H:i:s'));
        self::assertNull($record->expiresAt);
        self::assertTrue($this->bans->isBanned(self::TARGET_ID, $this->now));

        self::assertNull($this->sessionService->find($targetOne->rawToken));
        self::assertNull($this->sessionService->find($targetTwo->rawToken));
        self::assertNotNull($this->sessionService->find($adminSession->rawToken));
        self::assertSame(1, $this->sessionRepository->count());
    }

    public function testBanWithExpiryStoresExpiry(): void
    {
        $expiresAt = $this->now->modify('+1 day');

        $response = $this->makeHandler()->ban(
            $this->postAs($this->adminSession(), [
                'account_id' => (string) self::TARGET_ID,
                'expires_at' => $expiresAt->format('Y-m-d H:i:s'),
            ]),
            $this->response(),
        );

        self::assertSame(200, $response->getStatusCode());
        $record = $this->bans->find(self::TARGET_ID);
        self::assertNotNull($record);
        self::assertNotNull($record->expiresAt);
        self::assertSame($expiresAt->format('Y-m-d H:i:s'), $record->expiresAt->format('Y-m-d H:i:s'));
    }

    public function testBanCapsReasonAt255Characters(): void
    {
        $response = $this->makeHandler()->ban(
            $this->postAs($this->adminSession(), [
                'account_id' => (string) self::TARGET_ID,
                'reason' => str_repeat('a', 300),
            ]),
            $this->response(),
        );

        self::assertSame(200, $response->getStatusCode());
        $record = $this->bans->find(self::TARGET_ID);
        self::assertNotNull($record);
        self::assertSame(str_repeat('a', 255), $record->reason);
    }

    public function testBanRejectsInvalidAccount(): void
    {
        $response = $this->makeHandler()->ban(
            $this->postAs($this->adminSession(), ['account_id' => 'abc']),
            $this->response(),
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(['error' => 'invalid_account'], $this->jsonBody($response));
    }

    public function testBanRejectsInvalidExpiry(): void
    {
        $response = $this->makeHandler()->ban(
            $this->postAs($this->adminSession(), [
                'account_id' => (string) self::TARGET_ID,
                'expires_at' => 'not-a-date',
            ]),
            $this->response(),
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(['error' => 'invalid_expiry'], $this->jsonBody($response));
        self::assertNull($this->bans->find(self::TARGET_ID));
    }

    public function testBanRequiresCsrf(): void
    {
        $response = $this->makeHandler()->ban(
            $this->postRequest(
                $this->sessionCookies($this->adminSession()),
                ['account_id' => (string) self::TARGET_ID],
            ),
            $this->response(),
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(['error' => 'csrf_failed'], $this->jsonBody($response));
        self::assertNull($this->bans->find(self::TARGET_ID));
    }

    public function testUnbanRemovesBan(): void
    {
        $this->bans->ban(self::TARGET_ID, 'spam', self::ADMIN_ID, $this->now, null);
        self::assertTrue($this->bans->isBanned(self::TARGET_ID, $this->now));

        $response = $this->makeHandler()->unban(
            $this->postAs($this->adminSession(), ['account_id' => (string) self::TARGET_ID]),
            $this->response(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['status' => 'ok'], $this->jsonBody($response));
        self::assertNull($this->bans->find(self::TARGET_ID));
        self::assertFalse($this->bans->isBanned(self::TARGET_ID, $this->now));
    }
}
