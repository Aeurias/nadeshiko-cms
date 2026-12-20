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

final class EmailChangeSuccessTest extends EmailChangeHandlerTestCase
{
    public function testSuccessfulChangeSavesPendingIssuesTokenAndMailsNewAddress(): void
    {
        $this->seedVerifiedCmsAccount(42, 'hero@example.com');
        $created = $this->sessionService->create(42, 'password');

        $response = $this->post(
            '/profile/email',
            [
                'current_password' => 'correct-horse',
                'email' => ' New@Example.com ',
                '_csrf' => $created->rawCsrfToken,
            ],
            $this->sessionCookies($created),
            false,
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"status":"ok"', (string) $response->getBody());
        self::assertSame(
            [['accountId' => 42, 'email' => 'new@example.com']],
            $this->cmsAccounts->pendingSaves,
        );

        $record = $this->cmsAccounts->findByAccountId(42);
        self::assertNotNull($record);
        self::assertSame('new@example.com', $record->pendingEmail);
        self::assertSame('hero@example.com', $record->email);
        self::assertSame('hero@example.com', $record->verifiedEmail);
        self::assertNotNull($record->emailVerifiedAt);
        self::assertSame([], $this->accounts->emailsById);

        self::assertCount(1, $this->tokenRepository->records);
        $token = $this->tokenRepository->records[0] ?? null;
        self::assertNotNull($token);
        self::assertSame('PLAYERONE', $token->username);
        self::assertSame(TokenPurpose::EmailVerification, $token->purpose);

        self::assertCount(1, $this->mailer->sent);
        $mail = $this->mailer->sent[0] ?? null;
        self::assertNotNull($mail);
        self::assertSame('new@example.com', $mail->to);
        self::assertSame('Verify your email address', $mail->subject);
        self::assertStringContainsString('https://cms.example.com/auth/verify-email?token=', $mail->textBody);
        self::assertSame(1, preg_match('/token=([^\s]+)/', $mail->textBody, $matches));
        $rawToken = $matches[1];
        self::assertSame($token->tokenHash, $this->tokenService->hash($rawToken));

        $stepUpAt = $this->sessionService->find($created->rawToken)?->stepUpAt;
        self::assertNotNull($stepUpAt);
        self::assertSame($this->now->getTimestamp(), $stepUpAt->getTimestamp());
    }

    public function testSuccessfulChangeStillAnswersOkWhenMailDeliveryFails(): void
    {
        $this->mailer->throwsOnSend = true;
        $created = $this->sessionService->create(42, 'password');

        $response = $this->post(
            '/profile/email',
            [
                'current_password' => 'correct-horse',
                'email' => 'new@example.com',
                '_csrf' => $created->rawCsrfToken,
            ],
            $this->sessionCookies($created),
            false,
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"status":"ok"', (string) $response->getBody());
        self::assertSame(
            [['accountId' => 42, 'email' => 'new@example.com']],
            $this->cmsAccounts->pendingSaves,
        );
        self::assertCount(1, $this->tokenRepository->records);
        self::assertSame([], $this->mailer->sent);
    }
}
