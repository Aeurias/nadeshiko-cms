<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\App\Http\AuthPageRenderer;
use App\App\Http\EmailChangeHandler;
use App\App\Http\HttpSupport;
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
use App\Auth\WebsiteBanRepositoryInterface;
use App\Mail\EmailTokenLinkFactory;
use App\Mail\MailDeliveryException;
use App\Mail\MailerInterface;
use App\Mail\OutgoingEmail;
use App\Session\CreatedSession;
use App\Session\CsrfService;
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
use App\Tests\App\Support\EmailChangeHandlerTestCase;
use App\Tests\App\Support\EmailChangeFakeAccountRepository;
use App\Tests\App\Support\EmailChangeFakeCmsAccountRepository;
use App\Tests\App\Support\EmailChangeFakeMailer;
use App\Tests\App\Support\EmailChangeFakeTokenRepository;
use App\Tests\App\Support\EmailChangeFakeTurnstile;
use App\Tests\App\Support\FakeWebsiteBans;

final class EmailChangeHandlerTest extends EmailChangeHandlerTestCase
{
    public function testUnauthenticatedShowAnswers401(): void
    {
        $response = $this->get('/profile/email');

        self::assertSame(401, $response->getStatusCode());
        self::assertStringContainsString('"error":"authentication_required"', (string) $response->getBody());
        self::assertSame('', $this->lastTemplate);
    }

    public function testUnauthenticatedChangeAnswers401(): void
    {
        $response = $this->post('/profile/email', [
            'current_password' => 'correct-horse',
            'email' => 'new@example.com',
        ]);

        self::assertSame(401, $response->getStatusCode());
        self::assertStringContainsString('"error":"authentication_required"', (string) $response->getBody());
        self::assertSame([], $this->cmsAccounts->pendingSaves);
        self::assertSame([], $this->tokenRepository->records);
        self::assertSame([], $this->mailer->sent);
    }

    public function testClaimRestrictedSessionIsRefusedWithoutRepositoryWrites(): void
    {
        $created = $this->sessionService->create(42, 'password', claimRestricted: true);

        $show = $this->get('/profile/email', $this->sessionCookies($created));
        self::assertSame(403, $show->getStatusCode());
        self::assertStringContainsString('"error":"claim_required"', (string) $show->getBody());
        self::assertSame('', $this->lastTemplate);

        $change = $this->post(
            '/profile/email',
            [
                'current_password' => 'correct-horse',
                'email' => 'new@example.com',
                '_csrf' => $created->rawCsrfToken,
            ],
            $this->sessionCookies($created),
            false,
        );

        self::assertSame(403, $change->getStatusCode());
        self::assertStringContainsString('"error":"claim_required"', (string) $change->getBody());
        self::assertSame([], $this->cmsAccounts->pendingSaves);
        self::assertSame([], $this->tokenRepository->records);
        self::assertSame([], $this->mailer->sent);
        self::assertNull($this->sessionService->find($created->rawToken)?->stepUpAt);
    }

    public function testShowRendersEmailChangeFormWithVerifiedEmailPrefill(): void
    {
        $this->seedVerifiedCmsAccount(42, 'hero@example.com');
        $created = $this->sessionService->create(42, 'password');

        $response = $this->get('/profile/email', $this->sessionCookies($created));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('auth/email-change.twig', $this->lastTemplate);
        self::assertSame('hero@example.com', $this->lastPageData['email'] ?? null);
        self::assertNotSame('', $this->lastPageData['csrf_token'] ?? null);
    }

    public function testBannedAccountIsRefusedAndItsSessionsAreDestroyed(): void
    {
        $created = $this->sessionService->create(42, 'password');

        $response = $this->handlerWithBans(new FakeWebsiteBans(true))->change(
            $this->postRequest('/profile/email', $this->sessionCookies($created), [
                '_csrf' => $created->rawCsrfToken,
                'current_password' => 'correct-horse',
                'email' => 'new@example.com',
            ]),
            (new ResponseFactory())->createResponse(),
        );

        self::assertSame(401, $response->getStatusCode());
        self::assertStringContainsString('"error":"authentication_required"', (string) $response->getBody());
        self::assertNull($this->sessionService->find($created->rawToken));
        self::assertSame([], $this->cmsAccounts->pendingSaves);
        self::assertSame([], $this->tokenRepository->records);
        self::assertSame([], $this->mailer->sent);
    }

    public function testUnbannedAccountStillReachesEmailChange(): void
    {
        $created = $this->sessionService->create(42, 'password');

        $response = $this->handlerWithBans(new FakeWebsiteBans(false))->change(
            $this->postRequest('/profile/email', $this->sessionCookies($created), [
                '_csrf' => $created->rawCsrfToken,
                'current_password' => 'correct-horse',
                'email' => 'new@example.com',
            ]),
            (new ResponseFactory())->createResponse(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertNotNull($this->sessionService->find($created->rawToken));
        self::assertSame(
            [['accountId' => 42, 'email' => 'new@example.com']],
            $this->cmsAccounts->pendingSaves,
        );
    }

    public function testVerificationMailFollowsTheTokenAddressWhenPendingChangesConcurrently(): void
    {
        $this->seedVerifiedCmsAccount(42, 'hero@example.com');
        $created = $this->sessionService->create(42, 'password');
        $tokenEmail = null;

        $tokens = $this->createMock(TokenRepositoryInterface::class);
        $tokens->expects(self::once())
            ->method('replaceActive')
            ->willReturnCallback(
                function (
                    string $username,
                    TokenPurpose $purpose,
                    string $tokenHash,
                    DateTimeImmutable $expiresAt,
                    ?string $email = null,
                ) use (&$tokenEmail): int {
                    $tokenEmail = $email;
                    // A concurrent submission overwrites the pending
                    // address between this request's save and mail send.
                    $this->cmsAccounts->savePendingEmail(42, 'racer@example.com');

                    return 1;
                },
            );

        $response = $this->handlerWithTokenRepository($tokens)->change(
            $this->postRequest('/profile/email', $this->sessionCookies($created), [
                '_csrf' => $created->rawCsrfToken,
                'current_password' => 'correct-horse',
                'email' => 'new@example.com',
            ]),
            (new ResponseFactory())->createResponse(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('new@example.com', $tokenEmail);
        self::assertCount(1, $this->mailer->sent);
        $mail = $this->mailer->sent[0] ?? null;
        self::assertNotNull($mail);
        self::assertSame($tokenEmail, $mail->to);
    }

    private function handlerWithTokenRepository(TokenRepositoryInterface $tokenRepository): EmailChangeHandler
    {
        return new EmailChangeHandler(
            $this->accounts,
            $this->sessionService,
            new HttpSupport($this->csrfService, $this->sessionService, new EmailChangeFakeTurnstile()),
            new AuthPageRenderer($this->csrfService),
            new PasswordPolicy(),
            $this->cmsAccounts,
            $this->tokenService,
            $tokenRepository,
            $this->mailer,
            new EmailTokenLinkFactory('https://cms.example.com'),
            null,
        );
    }

    private function handlerWithBans(WebsiteBanRepositoryInterface $websiteBans): EmailChangeHandler
    {
        return new EmailChangeHandler(
            $this->accounts,
            $this->sessionService,
            new HttpSupport($this->csrfService, $this->sessionService, new EmailChangeFakeTurnstile()),
            new AuthPageRenderer($this->csrfService),
            new PasswordPolicy(),
            $this->cmsAccounts,
            $this->tokenService,
            $this->tokenRepository,
            $this->mailer,
            new EmailTokenLinkFactory('https://cms.example.com'),
            null,
            $websiteBans,
        );
    }
}
