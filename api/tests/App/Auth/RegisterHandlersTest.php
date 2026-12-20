<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App\Auth;

use App\Auth\SecurityEventType;
use App\Auth\Srp6Verifier;
use App\Auth\TokenPurpose;
use App\Mail\EmailTokenLinkFactory;
use App\RateLimit\RateLimitScope;
use App\Tests\App\Support\FakeMailer;
use App\Tests\App\Support\FakeRateLimiter;
use App\Tests\App\Support\FakeSecurityEventRepository;
use App\Tests\App\Support\HandlerTestCase;

final class RegisterHandlersTest extends HandlerTestCase
{
    public function testRegisterCreatesVerifierShapedAccountAndVerificationToken(): void
    {
        $app = $this->makeApp();

        $response = $this->post($app, '/auth/register', [
            'username' => 'NewHero',
            'password' => 'secret123456',
            'cf-turnstile-response' => 'widget-token',
        ]);

        self::assertSame(201, $response->getStatusCode());
        self::assertStringContainsString('"status":"ok"', (string) $response->getBody());
        self::assertCount(1, $this->createdAccounts);
        $created = $this->createdAccounts[0];
        self::assertSame('NEWHERO', $created['username']);
        self::assertSame(Srp6Verifier::SALT_LENGTH, strlen($created['salt']));
        self::assertSame(Srp6Verifier::VERIFIER_LENGTH, strlen($created['verifier']));
        self::assertTrue(Srp6Verifier::verify('NEWHERO', 'secret123456', $created['salt'], $created['verifier']));
        $body = (string) $response->getBody();
        self::assertStringNotContainsString(bin2hex($created['verifier']), $body);
        self::assertStringNotContainsString('secret123456', $body);

        self::assertCount(1, $this->tokenRepository->records);
        $token = $this->tokenRepository->records[0];
        self::assertSame('NEWHERO', $token->username);
        self::assertSame(TokenPurpose::EmailVerification, $token->purpose);
    }

    public function testRegisterPersistsPostedEmailOnNewAccount(): void
    {
        $app = $this->makeApp();

        $response = $this->post($app, '/auth/register', [
            'username' => 'MailHero',
            'password' => 'secret123456',
            'email' => 'hero@example.com',
            'cf-turnstile-response' => 'widget-token',
        ]);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame(['hero@example.com'], array_values($this->accounts->emailsById));
    }

    public function testRegisterRejectsInvalidCredentialShape(): void
    {
        $app = $this->makeApp();

        $response = $this->post($app, '/auth/register', [
            'username' => 'NewHero',
            'password' => str_repeat('a', 17),
            'cf-turnstile-response' => 'widget-token',
        ]);

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('"error":"invalid_credentials_shape"', (string) $response->getBody());
        self::assertStringContainsString('password_too_long', (string) $response->getBody());
        self::assertSame([], $this->createdAccounts);
    }

    public function testRegisterDuplicateUsernameReturnsIdenticalSuccessResponseWithoutCreating(): void
    {
        $mailer = new FakeMailer();
        $app = $this->makeApp(
            mailer: $mailer,
            storedEmailLookup: static fn (string $username): string => 'stored@example.com',
        );
        $this->accounts->addAccount(9, 'Taken', 'secret123456');

        $response = $this->post($app, '/auth/register', [
            'username' => 'Taken',
            'password' => 'secret123456',
            'cf-turnstile-response' => 'widget-token',
        ]);

        self::assertSame(201, $response->getStatusCode());
        $duplicateBody = (string) $response->getBody();
        self::assertSame('{"status":"ok"}', $duplicateBody);
        self::assertSame([], $this->createdAccounts);
        self::assertSame([], $this->tokenRepository->records);
        self::assertSame([], $mailer->sent);

        $success = $this->post($app, '/auth/register', [
            'username' => 'NewHero',
            'password' => 'secret123456',
            'cf-turnstile-response' => 'widget-token',
        ]);

        self::assertSame($response->getStatusCode(), $success->getStatusCode());
        self::assertSame($duplicateBody, (string) $success->getBody());
    }

    public function testRegisterShapeFailureAsABrowserFormRerendersWithFieldErrors(): void
    {
        $app = $this->makeApp();

        $response = $this->post($app, '/auth/register', [
            'username' => str_repeat('a', 18),
            'email' => 'hero@example.com',
            'password' => 'secret123456',
            'cf-turnstile-response' => 'widget-token',
        ], accept: 'text/html');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('auth/register.twig', $this->lastTemplate);
        self::assertArrayHasKey('username', $this->lastPageData['field_errors']);
        self::assertStringContainsString('17', $this->lastPageData['field_errors']['username']);
        self::assertSame(str_repeat('a', 18), $this->lastPageData['values']['username']);
        self::assertSame('hero@example.com', $this->lastPageData['values']['email']);
        self::assertSame([], $this->createdAccounts);
    }

    public function testRegisterPasswordMismatchAsABrowserFormRerenders(): void
    {
        $app = $this->makeApp();

        $response = $this->post($app, '/auth/register', [
            'username' => 'NewHero',
            'password' => 'secret123456',
            'password_confirmation' => 'secret123457',
            'cf-turnstile-response' => 'widget-token',
        ], accept: 'text/html');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('auth/register.twig', $this->lastTemplate);
        self::assertArrayHasKey('password_confirmation', $this->lastPageData['field_errors']);
        self::assertSame([], $this->createdAccounts);
    }

    public function testRegisterSuccessAsABrowserFormShowsTheNeutralSentPage(): void
    {
        $app = $this->makeApp();

        $response = $this->post($app, '/auth/register', [
            'username' => 'NewHero',
            'password' => 'secret123456',
            'cf-turnstile-response' => 'widget-token',
        ], accept: 'text/html');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('auth/register-sent.twig', $this->lastTemplate);
        self::assertCount(1, $this->createdAccounts);
    }

    public function testRegisterDuplicateAsABrowserFormShowsTheSameSentPage(): void
    {
        $app = $this->makeApp();
        $this->accounts->addAccount(9, 'Taken', 'secret123456');

        $response = $this->post($app, '/auth/register', [
            'username' => 'Taken',
            'password' => 'secret123456',
            'cf-turnstile-response' => 'widget-token',
        ], accept: 'text/html');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('auth/register-sent.twig', $this->lastTemplate);
        self::assertSame([], $this->createdAccounts);
    }

    public function testRegisterWithoutCreatorSeamAnswersUnavailable(): void
    {
        $app = $this->makeApp(turnstileSuccess: true, withSeams: false);

        $response = $this->post($app, '/auth/register', [
            'username' => 'NewHero',
            'password' => 'secret123456',
            'cf-turnstile-response' => 'widget-token',
        ]);

        self::assertSame(503, $response->getStatusCode());
        self::assertStringContainsString('"error":"registration_unavailable"', (string) $response->getBody());
    }

    public function testTurnstileFailureBlocksRegisterBeforeAccountLookup(): void
    {
        $app = $this->makeApp(turnstileSuccess: false);

        $response = $this->post($app, '/auth/register', [
            'username' => 'NewHero',
            'password' => 'secret123456',
            'cf-turnstile-response' => 'bad-token',
        ]);

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('"error":"verification_failed"', (string) $response->getBody());
        self::assertSame(1, $this->turnstile->calls);
        self::assertSame(0, $this->accounts->findCalls);
        self::assertSame([], $this->createdAccounts);
    }

    public function testRegisterSendsVerificationEmailOnlyToStoredEmail(): void
    {
        $mailer = new FakeMailer();
        $app = $this->makeApp(
            mailer: $mailer,
            emailLinks: new EmailTokenLinkFactory('https://cms.example.com'),
            storedEmailLookup: static fn (string $username): ?string => $username === 'NEWHERO'
                ? 'stored@example.com'
                : null,
        );

        $response = $this->post($app, '/auth/register', [
            'username' => 'NewHero',
            'email' => 'attacker@example.com',
            'password' => 'secret123456',
            'cf-turnstile-response' => 'widget-token',
        ]);

        self::assertSame(201, $response->getStatusCode());
        self::assertCount(1, $mailer->sent);
        $email = $mailer->sent[0];
        self::assertSame('stored@example.com', $email->to);
        self::assertStringContainsString(
            'https://cms.example.com/auth/verify-email?token=',
            $email->textBody,
        );
        self::assertSame(1, preg_match('/token=([^\s]+)/', $email->textBody, $matches));
        $rawToken = $matches[1];
        self::assertStringNotContainsString($rawToken, (string) $response->getBody());
        self::assertCount(1, $this->tokenRepository->records);
    }

    public function testRegisterWithoutStoredEmailSendsNoMailButStillRegisters(): void
    {
        $mailer = new FakeMailer();
        $app = $this->makeApp(mailer: $mailer);

        $response = $this->post($app, '/auth/register', [
            'username' => 'NewHero',
            'email' => 'posted@example.com',
            'password' => 'secret123456',
            'cf-turnstile-response' => 'widget-token',
        ]);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame([], $mailer->sent);
        self::assertCount(1, $this->createdAccounts);
    }

    public function testVerifyEmailGetPeeksWithoutConsumingAndPostConsumes(): void
    {
        $app = $this->makeApp();
        $this->tokenRepository->save(
            'NEWHERO',
            TokenPurpose::EmailVerification,
            $this->tokenService->hash('verify-raw-token'),
            $this->now->modify('+1 hour'),
        );

        $bogus = $this->get($app, '/auth/verify-email?token=bogus-token');
        self::assertSame(200, $bogus->getStatusCode());
        self::assertSame('auth/message.twig', $this->lastTemplate);
        $invalidHeading = $this->lastPageData['heading'] ?? null;
        $invalidMessage = $this->lastPageData['message'] ?? null;
        self::assertIsString($invalidHeading);
        self::assertIsString($invalidMessage);
        $record = $this->tokenRepository->records[0];
        self::assertNull($record->consumedAt);

        $landing = $this->get($app, '/auth/verify-email?token=verify-raw-token');
        self::assertSame(200, $landing->getStatusCode());
        self::assertSame('auth/message.twig', $this->lastTemplate);
        self::assertSame('Confirm your email address', $this->lastPageData['heading'] ?? null);
        self::assertSame('verify-raw-token', $this->lastPageData['verify_token'] ?? null);
        self::assertSame('/auth/verify-email', $this->lastPageData['verify_email_action'] ?? null);
        $record = $this->tokenRepository->records[0];
        self::assertNull($record->consumedAt);

        $confirmed = $this->post($app, '/auth/verify-email', ['token' => 'verify-raw-token']);
        self::assertSame(200, $confirmed->getStatusCode());
        self::assertSame('auth/message.twig', $this->lastTemplate);
        self::assertStringContainsString('Email verified', json_encode($this->lastPageData, JSON_THROW_ON_ERROR));
        $record = $this->tokenRepository->records[0];
        self::assertNotNull($record->consumedAt);

        $reused = $this->post($app, '/auth/verify-email', ['token' => 'verify-raw-token']);
        self::assertSame(200, $reused->getStatusCode());
        self::assertSame($invalidHeading, $this->lastPageData['heading']);
        self::assertSame($invalidMessage, $this->lastPageData['message']);
    }

    public function testBlockedRegisterReturns429WithoutCreation(): void
    {
        $limiter = new FakeRateLimiter();
        $limiter->blockedRetryAfter[RateLimitScope::RegisterIp->value] = 45;
        $app = $this->makeApp(rateLimiter: $limiter);

        $response = $this->post($app, '/auth/register', [
            'username' => 'NewHero',
            'password' => 'secret123456',
            'cf-turnstile-response' => 'widget-token',
        ]);

        self::assertSame(429, $response->getStatusCode());
        self::assertStringContainsString('"error":"rate_limited"', (string) $response->getBody());
        self::assertStringContainsString('"retry_after":45', (string) $response->getBody());
        self::assertSame([], $this->createdAccounts);
    }

    public function testVerifyEmailPostRecordsVerificationCompletedEvent(): void
    {
        $events = new FakeSecurityEventRepository();
        $app = $this->makeApp(securityEvents: $events);
        $this->accounts->addAccount(55, 'VerifyHero', 'secret123456');
        $this->tokenRepository->save(
            'VERIFYHERO',
            TokenPurpose::EmailVerification,
            $this->tokenService->hash('verify-raw-token'),
            $this->now->modify('+1 hour'),
        );

        $response = $this->post(
            $app,
            '/auth/verify-email',
            ['token' => 'verify-raw-token'],
            remoteAddr: '198.51.100.6',
            userAgent: 'TestBrowser/1.0',
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('Email verified', $this->lastPageData['heading'] ?? null);
        self::assertCount(1, $events->records);
        $knownEvent = $events->records[0];
        self::assertSame(55, $knownEvent['accountId']);
        self::assertSame('VERIFYHERO', $knownEvent['canonicalUsername']);
        self::assertSame(
            SecurityEventType::EmailVerificationCompleted,
            $knownEvent['eventType'],
        );
        self::assertNull($knownEvent['authMethod']);
        self::assertSame('198.51.100.6', $knownEvent['ipAddress']);
        self::assertSame('TestBrowser/1.0', $knownEvent['userAgent']);

        $this->tokenRepository->save(
            'GHOSTVERIFY',
            TokenPurpose::EmailVerification,
            $this->tokenService->hash('verify-ghost-token'),
            $this->now->modify('+1 hour'),
        );
        $this->post(
            $app,
            '/auth/verify-email',
            ['token' => 'verify-ghost-token'],
            remoteAddr: '198.51.100.7',
            userAgent: 'TestBrowser/2.0',
        );

        $ghostEvent = $events->records[count($events->records) - 1];
        self::assertNull($ghostEvent['accountId']);
        self::assertSame('GHOSTVERIFY', $ghostEvent['canonicalUsername']);
        self::assertSame(
            SecurityEventType::EmailVerificationCompleted,
            $ghostEvent['eventType'],
        );
    }
}
