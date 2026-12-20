<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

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
use App\Tests\App\Support\ClaimHandlerTestCase;
use App\Tests\App\Support\ClaimFakeAccountRepository;
use App\Tests\App\Support\ClaimFakeCmsAccountRepository;
use App\Tests\App\Support\ClaimFakeMailer;
use App\Tests\App\Support\ClaimFakeTokenRepository;
use App\Tests\App\Support\ClaimFakeTurnstile;

final class ClaimHandlerTest extends ClaimHandlerTestCase
{
    public function testUnauthenticatedShowAnswers401(): void
    {
        $response = $this->get('/auth/claim');

        self::assertSame(401, $response->getStatusCode());
        self::assertStringContainsString('"error":"authentication_required"', (string) $response->getBody());
    }

    public function testUnauthenticatedSubmitAnswers401(): void
    {
        $response = $this->post('/auth/claim', ['email' => 'hero@example.com']);

        self::assertSame(401, $response->getStatusCode());
        self::assertStringContainsString('"error":"authentication_required"', (string) $response->getBody());
        self::assertSame([], $this->cmsAccounts->pendingSaves);
        self::assertSame([], $this->tokenRepository->records);
        self::assertSame([], $this->mailer->sent);
    }

    public function testShowRendersClaimFormWithPendingEmailPrefill(): void
    {
        $this->cmsAccounts->ensureForAccount(42, CmsAccountSource::Claim);
        $this->cmsAccounts->savePendingEmail(42, 'pending@example.com');
        $created = $this->sessionService->create(42, 'password', claimRestricted: true);

        $response = $this->get('/auth/claim', $this->sessionCookies($created));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('auth/claim.twig', $this->lastTemplate);
        self::assertSame('pending@example.com', $this->lastPageData['email'] ?? null);
        self::assertNotSame('', $this->lastPageData['csrf_token'] ?? null);
    }

    public function testShowWhenVerifiedRendersVerifiedMessage(): void
    {
        $this->seedVerifiedCmsAccount(42, 'hero@example.com');
        $created = $this->sessionService->create(42, 'password');

        $response = $this->get('/auth/claim', $this->sessionCookies($created));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('auth/message.twig', $this->lastTemplate);
        self::assertSame('Email verified', $this->lastPageData['heading'] ?? null);
        self::assertSame(
            'Your email address has already been verified. You can sign in normally.',
            $this->lastPageData['message'] ?? null,
        );
    }

    public function testSubmitSavesPendingIssuesTokenAndMailsPendingAddress(): void
    {
        $created = $this->sessionService->create(42, 'password', claimRestricted: true);

        $response = $this->post(
            '/auth/claim',
            ['email' => ' Hero@Example.com ', '_csrf' => $created->rawCsrfToken],
            $this->sessionCookies($created),
            false,
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"status":"ok"', (string) $response->getBody());
        self::assertSame(
            [['accountId' => 42, 'email' => 'hero@example.com']],
            $this->cmsAccounts->pendingSaves,
        );
        $record = $this->cmsAccounts->findByAccountId(42);
        self::assertNotNull($record);
        self::assertSame('hero@example.com', $record->pendingEmail);
        self::assertSame(CmsAccountSource::Claim, $record->source);

        self::assertCount(1, $this->tokenRepository->records);
        $token = $this->tokenRepository->records[0] ?? null;
        self::assertNotNull($token);
        self::assertSame('42', $token->username);
        self::assertSame(TokenPurpose::EmailVerification, $token->purpose);

        self::assertCount(1, $this->mailer->sent);
        $mail = $this->mailer->sent[0] ?? null;
        self::assertNotNull($mail);
        self::assertSame('hero@example.com', $mail->to);
        self::assertSame('Verify your email address', $mail->subject);
        self::assertStringContainsString('https://cms.example.com/auth/verify-email?token=', $mail->textBody);
        self::assertSame(1, preg_match('/token=([^\s]+)/', $mail->textBody, $matches));
        $rawToken = $matches[1];
        self::assertSame($token->tokenHash, $this->tokenService->hash($rawToken));
    }

    public function testSubmitRefusesVerifiedAccountAndWritesNothing(): void
    {
        $this->seedVerifiedCmsAccount(42, 'hero@example.com');
        $created = $this->sessionService->create(42, 'password');

        $response = $this->post(
            '/auth/claim',
            ['email' => 'attacker@example.com', '_csrf' => $created->rawCsrfToken],
            $this->sessionCookies($created),
            false,
        );

        self::assertSame(409, $response->getStatusCode());
        self::assertStringContainsString('"error":"already_verified"', (string) $response->getBody());
        self::assertSame([], $this->cmsAccounts->pendingSaves);
        self::assertSame([], $this->tokenRepository->records);
        self::assertSame([], $this->mailer->sent);
        $record = $this->cmsAccounts->findByAccountId(42);
        self::assertNotNull($record);
        self::assertSame('hero@example.com', $record->verifiedEmail);
        self::assertNull($record->pendingEmail);
    }

    public function testSubmitStillClaimsForUnverifiedAccount(): void
    {
        $created = $this->sessionService->create(42, 'password', claimRestricted: true);

        $response = $this->post(
            '/auth/claim',
            ['email' => 'hero@example.com', '_csrf' => $created->rawCsrfToken],
            $this->sessionCookies($created),
            false,
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"status":"ok"', (string) $response->getBody());
        self::assertSame(
            [['accountId' => 42, 'email' => 'hero@example.com']],
            $this->cmsAccounts->pendingSaves,
        );
        self::assertCount(1, $this->tokenRepository->records);
        self::assertCount(1, $this->mailer->sent);
    }

    public function testSubmitKeysTokenByCanonicalUsernameWhenAccountResolves(): void
    {
        $this->accounts->addAccount(42, 'PlayerOne', 'correct-horse');
        $created = $this->sessionService->create(42, 'password', claimRestricted: true);

        $response = $this->post(
            '/auth/claim',
            ['email' => 'hero@example.com', '_csrf' => $created->rawCsrfToken],
            $this->sessionCookies($created),
            false,
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertCount(1, $this->tokenRepository->records);
        $token = $this->tokenRepository->records[0] ?? null;
        self::assertNotNull($token);
        self::assertSame('PLAYERONE', $token->username);
    }

    public function testSubmitWithInvalidEmailAnswers400AndWritesNothing(): void
    {
        $created = $this->sessionService->create(42, 'password', claimRestricted: true);

        $response = $this->post(
            '/auth/claim',
            ['email' => 'not-an-email', '_csrf' => $created->rawCsrfToken],
            $this->sessionCookies($created),
            false,
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('"error":"invalid_email"', (string) $response->getBody());
        self::assertSame([], $this->cmsAccounts->ensureCalls);
        self::assertSame([], $this->cmsAccounts->pendingSaves);
        self::assertSame([], $this->tokenRepository->records);
        self::assertSame([], $this->mailer->sent);
    }

    public function testSubmitWithWrongCsrfAnswers400AndWritesNothing(): void
    {
        $created = $this->sessionService->create(42, 'password', claimRestricted: true);

        $response = $this->post(
            '/auth/claim',
            ['email' => 'hero@example.com', '_csrf' => 'wrong-token'],
            $this->sessionCookies($created),
            false,
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('"error":"csrf_failed"', (string) $response->getBody());
        self::assertSame([], $this->cmsAccounts->pendingSaves);
        self::assertSame([], $this->tokenRepository->records);
        self::assertSame([], $this->mailer->sent);
    }
}
