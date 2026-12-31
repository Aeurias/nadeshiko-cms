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

final class AdminOpsAccountRecoveryHandlerTest extends AdminOpsHandlerTestCase
{
    public function testForcePasswordResetMailsStoredAddressOnly(): void
    {
        $targetSession = $this->sessionService->create(self::TARGET_ID, 'password');

        $response = $this->makeHandler()->forcePasswordReset(
            $this->postAs($this->adminSession(), [
                'account_id' => (string) self::TARGET_ID,
                'email' => 'attacker@evil.example',
            ]),
            $this->response(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['status' => 'ok'], $this->jsonBody($response));

        self::assertCount(1, $this->mailer->sent);
        $mail = $this->mailer->sent[0];
        self::assertSame('stored@example.com', $mail->to);
        self::assertStringContainsString('/auth/password/reset?token=', $mail->textBody);

        self::assertCount(1, $this->tokenRepository->records);
        $tokenRecord = $this->tokenRepository->records[0];
        self::assertSame('PLAYER', $tokenRecord->username);
        self::assertSame(TokenPurpose::PasswordReset, $tokenRecord->purpose);

        self::assertSame(1, preg_match('/token=([^\s]+)/', $mail->textBody, $matches));
        $rawToken = urldecode($matches[1]);
        self::assertTrue($this->tokenService->matches($rawToken, $tokenRecord->tokenHash));

        self::assertNull($this->sessionService->find($targetSession->rawToken));
    }

    public function testForcePasswordResetUnknownAccountIs404(): void
    {
        $response = $this->makeHandler()->forcePasswordReset(
            $this->postAs($this->adminSession(), ['account_id' => '999']),
            $this->response(),
        );

        self::assertSame(404, $response->getStatusCode());
        self::assertSame(['error' => 'account_not_found'], $this->jsonBody($response));
        self::assertSame([], $this->mailer->sent);
        self::assertSame([], $this->tokenRepository->records);
    }

    public function testForcePasswordResetMailFailureKeepsSessionAndIssuesNoToken(): void
    {
        $this->mailer->throwsOnSend = true;
        $targetSession = $this->sessionService->create(self::TARGET_ID, 'password');

        $response = $this->makeHandler()->forcePasswordReset(
            $this->postAs($this->adminSession(), ['account_id' => (string) self::TARGET_ID]),
            $this->response(),
        );

        self::assertSame(502, $response->getStatusCode());
        self::assertSame(['error' => 'mail_failed'], $this->jsonBody($response));
        self::assertSame([], $this->tokenRepository->records);
        self::assertNotNull($this->sessionService->find($targetSession->rawToken));
    }

    public function testForcePasswordResetWithoutStoredEmailIs409AndIssuesNoToken(): void
    {
        $this->storedEmails = [];
        $targetSession = $this->sessionService->create(self::TARGET_ID, 'password');

        $response = $this->makeHandler()->forcePasswordReset(
            $this->postAs($this->adminSession(), ['account_id' => (string) self::TARGET_ID]),
            $this->response(),
        );

        self::assertSame(409, $response->getStatusCode());
        self::assertSame(['error' => 'email_unavailable'], $this->jsonBody($response));
        self::assertSame([], $this->tokenRepository->records);
        self::assertSame([], $this->mailer->sent);
        self::assertNotNull($this->sessionService->find($targetSession->rawToken));
    }

    public function testForcePasswordResetWithoutLookupIs409(): void
    {
        $this->storedEmailLookup = null;

        $response = $this->makeHandler()->forcePasswordReset(
            $this->postAs($this->adminSession(), ['account_id' => (string) self::TARGET_ID]),
            $this->response(),
        );

        self::assertSame(409, $response->getStatusCode());
        self::assertSame(['error' => 'email_unavailable'], $this->jsonBody($response));
        self::assertSame([], $this->tokenRepository->records);
        self::assertSame([], $this->mailer->sent);
    }

    public function testTerminateSessionsTerminatesAndClearsBuckets(): void
    {
        $limiter = new InMemoryRateLimiter();
        $identifier = HttpSupport::rateLimitAccountIdentifier('Player');
        $limiter->recordFailure('login_account', $identifier);
        $limiter->recordFailure('login_account', $identifier);
        $limiter->recordFailure('login_account', $identifier);
        $limiter->recordFailure('reset_account', $identifier);
        $limiter->recordFailure('reset_account', $identifier);
        self::assertSame(3, $limiter->check('login_account', $identifier)->attempts);
        self::assertSame(2, $limiter->check('reset_account', $identifier)->attempts);

        $targetOne = $this->sessionService->create(self::TARGET_ID, 'password');
        $targetTwo = $this->sessionService->create(self::TARGET_ID, 'password');

        $response = $this->makeHandler(rateLimiter: $limiter)->terminateSessions(
            $this->postAs($this->adminSession(), ['account_id' => (string) self::TARGET_ID]),
            $this->response(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['status' => 'ok', 'terminated' => 2], $this->jsonBody($response));
        self::assertNull($this->sessionService->find($targetOne->rawToken));
        self::assertNull($this->sessionService->find($targetTwo->rawToken));
        self::assertSame(0, $limiter->check('login_account', $identifier)->attempts);
        self::assertSame(0, $limiter->check('reset_account', $identifier)->attempts);
    }

    public function testTerminateSessionsRejectsInvalidAccount(): void
    {
        $response = $this->makeHandler()->terminateSessions(
            $this->postAs($this->adminSession(), ['account_id' => '']),
            $this->response(),
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(['error' => 'invalid_account'], $this->jsonBody($response));
    }
}
