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

final class EmailChangeValidationTest extends EmailChangeHandlerTestCase
{
    public function testChangeWithWrongCurrentPasswordAnswers400AndWritesNothing(): void
    {
        $this->seedVerifiedCmsAccount(42, 'hero@example.com');
        $created = $this->sessionService->create(42, 'password');

        $response = $this->post(
            '/profile/email',
            [
                'current_password' => 'wrong-password',
                'email' => 'new@example.com',
                '_csrf' => $created->rawCsrfToken,
            ],
            $this->sessionCookies($created),
            false,
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('"error":"invalid_credentials"', (string) $response->getBody());
        self::assertSame([], $this->cmsAccounts->pendingSaves);
        self::assertSame([], $this->tokenRepository->records);
        self::assertSame([], $this->mailer->sent);
        $record = $this->cmsAccounts->findByAccountId(42);
        self::assertNotNull($record);
        self::assertNull($record->pendingEmail);
        self::assertSame('hero@example.com', $record->email);
        self::assertNull($this->sessionService->find($created->rawToken)?->stepUpAt);
    }

    public function testChangeWithInvalidEmailAnswers400AndWritesNothing(): void
    {
        $created = $this->sessionService->create(42, 'password');

        $response = $this->post(
            '/profile/email',
            [
                'current_password' => 'correct-horse',
                'email' => 'not-an-email',
                '_csrf' => $created->rawCsrfToken,
            ],
            $this->sessionCookies($created),
            false,
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('"error":"invalid_email"', (string) $response->getBody());
        self::assertSame([], $this->cmsAccounts->pendingSaves);
        self::assertSame([], $this->tokenRepository->records);
        self::assertSame([], $this->mailer->sent);
    }

    public function testChangeWithSameVerifiedEmailAnswers400AndWritesNothing(): void
    {
        $this->seedVerifiedCmsAccount(42, 'hero@example.com');
        $created = $this->sessionService->create(42, 'password');

        $response = $this->post(
            '/profile/email',
            [
                'current_password' => 'correct-horse',
                'email' => 'HERO@example.com',
                '_csrf' => $created->rawCsrfToken,
            ],
            $this->sessionCookies($created),
            false,
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('"error":"invalid_email"', (string) $response->getBody());
        self::assertSame([], $this->cmsAccounts->pendingSaves);
        self::assertSame([], $this->tokenRepository->records);
        self::assertSame([], $this->mailer->sent);
    }

    public function testChangeWithWrongCsrfAnswers400AndWritesNothing(): void
    {
        $created = $this->sessionService->create(42, 'password');

        $response = $this->post(
            '/profile/email',
            [
                'current_password' => 'correct-horse',
                'email' => 'new@example.com',
                '_csrf' => 'wrong-token',
            ],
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
