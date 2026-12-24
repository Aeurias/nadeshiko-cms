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

final class ClaimEmailVerificationTest extends ClaimHandlerTestCase
{
    public function testVerifyEmailPostWithoutCsrfFailsAndConsumesNothing(): void
    {
        $this->accounts->addAccount(42, 'NewHero', 'secret123');
        $this->cmsAccounts->ensureForAccount(42, CmsAccountSource::Registration);
        $this->cmsAccounts->savePendingEmail(42, 'hero@example.com');
        $this->tokenRepository->save(
            'NEWHERO',
            TokenPurpose::EmailVerification,
            $this->tokenService->hash('verify-raw-token'),
            $this->now->modify('+1 hour'),
        );

        $response = $this->registerHandler->verifyEmail(
            $this->postRequest('/auth/verify-email', [], ['token' => 'verify-raw-token']),
            $this->response(),
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('"error":"csrf_failed"', (string) $response->getBody());
        $token = $this->tokenRepository->records[0] ?? null;
        self::assertNotNull($token);
        self::assertNull($token->consumedAt);
        $record = $this->cmsAccounts->findByAccountId(42);
        self::assertNotNull($record);
        self::assertNull($record->emailVerifiedAt);
        self::assertSame([], $this->accounts->emailsById);
    }

    public function testVerifyEmailPageValidTokenIssuesPreAuthCsrfPair(): void
    {
        $this->tokenRepository->save(
            'NEWHERO',
            TokenPurpose::EmailVerification,
            $this->tokenService->hash('verify-raw-token'),
            $this->now->modify('+1 hour'),
        );

        $response = $this->get('/auth/verify-email?token=verify-raw-token');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('auth/message.twig', $this->lastTemplate);
        self::assertSame('verify-raw-token', $this->lastPageData['verify_token'] ?? null);
        $csrfToken = $this->lastPageData['csrf_token'] ?? null;
        self::assertIsString($csrfToken);
        self::assertNotSame('', $csrfToken);
        self::assertStringContainsString('__Host-wow-csrf=', $response->getHeaderLine('Set-Cookie'));
        $token = $this->tokenRepository->records[0] ?? null;
        self::assertNotNull($token);
        self::assertNull($token->consumedAt);
    }

    public function testNumericClaimTokenResolvesAccountByIdAndPromotes(): void
    {
        $this->accounts->addAccount(42, 'NewHero', 'secret123');
        $this->cmsAccounts->ensureForAccount(42, CmsAccountSource::Claim);
        $this->cmsAccounts->savePendingEmail(42, 'hero@example.com');
        $this->tokenRepository->save(
            '42',
            TokenPurpose::EmailVerification,
            $this->tokenService->hash('numeric-claim-token'),
            $this->now->modify('+1 hour'),
        );

        $response = $this->post('/auth/verify-email', ['token' => 'numeric-claim-token']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('Email verified', $this->lastPageData['heading'] ?? null);
        $record = $this->cmsAccounts->findByAccountId(42);
        self::assertNotNull($record);
        self::assertNotNull($record->emailVerifiedAt);
        self::assertSame('hero@example.com', $record->verifiedEmail);
        self::assertSame([42 => 'hero@example.com'], $this->accounts->emailsById);
    }

    public function testSecondAccountCanVerifyAnEmailAlreadyVerifiedOnAnotherAccount(): void
    {
        $this->accounts->addAccount(42, 'FirstHero', 'secret123');
        $this->accounts->addAccount(43, 'SecondHero', 'secret456');
        $this->cmsAccounts->ensureForAccount(42, CmsAccountSource::Registration);
        $this->cmsAccounts->ensureForAccount(43, CmsAccountSource::Registration);
        $this->cmsAccounts->savePendingEmail(42, 'shared@example.com');
        $this->cmsAccounts->savePendingEmail(43, 'shared@example.com');
        self::assertTrue(
            $this->cmsAccounts->promoteVerifiedEmail(42, 'shared@example.com', $this->now),
        );
        $this->tokenRepository->save(
            'SECONDHERO',
            TokenPurpose::EmailVerification,
            $this->tokenService->hash('shared-email-token'),
            $this->now->modify('+1 hour'),
        );

        $response = $this->post('/auth/verify-email', ['token' => 'shared-email-token']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('Email verified', $this->lastPageData['heading'] ?? null);
        $record = $this->cmsAccounts->findByAccountId(43);
        self::assertNotNull($record);
        self::assertNotNull($record->emailVerifiedAt);
        self::assertSame('shared@example.com', $record->verifiedEmail);
        self::assertSame([43 => 'shared@example.com'], $this->accounts->emailsById);
    }

    public function testVerifyEmailWithPreAuthPairPromotesAndSavesGameEmail(): void
    {
        $this->accounts->addAccount(42, 'NewHero', 'secret123');
        $this->cmsAccounts->ensureForAccount(42, CmsAccountSource::Registration);
        $this->cmsAccounts->savePendingEmail(42, 'hero@example.com');
        $this->tokenRepository->save(
            'NEWHERO',
            TokenPurpose::EmailVerification,
            $this->tokenService->hash('verify-raw-token'),
            $this->now->modify('+1 hour'),
        );

        $response = $this->post('/auth/verify-email', ['token' => 'verify-raw-token']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('auth/message.twig', $this->lastTemplate);
        self::assertSame('Email verified', $this->lastPageData['heading'] ?? null);
        $token = $this->tokenRepository->records[0] ?? null;
        self::assertNotNull($token);
        self::assertNotNull($token->consumedAt);

        $record = $this->cmsAccounts->findByAccountId(42);
        self::assertNotNull($record);
        self::assertNotNull($record->emailVerifiedAt);
        self::assertSame('hero@example.com', $record->email);
        self::assertSame('hero@example.com', $record->verifiedEmail);
        self::assertNull($record->pendingEmail);
        self::assertSame([42 => 'hero@example.com'], $this->accounts->emailsById);
    }
}
