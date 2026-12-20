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
use App\Tests\App\Support\FakeMailer;
use App\Tests\App\Support\FakeSecurityEventRepository;
use App\Tests\App\Support\HandlerTestCase;

final class PasswordResetHandlersTest extends HandlerTestCase
{
    public function testPasswordResetRequestForUnknownUserIsGenericSuccess(): void
    {
        $app = $this->makeApp();

        $response = $this->post($app, '/auth/password/request-reset', [
            'username' => 'Ghost',
            'cf-turnstile-response' => 'widget-token',
        ]);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"status":"ok"', (string) $response->getBody());
        self::assertSame([], $this->tokenRepository->records);
    }

    public function testPasswordResetRequestForKnownUserIssuesTokenPrivately(): void
    {
        $app = $this->makeApp();
        $this->accounts->addAccount(7, 'Hero', 'oldpass123');

        $response = $this->post($app, '/auth/password/request-reset', [
            'username' => 'Hero',
            'cf-turnstile-response' => 'widget-token',
        ]);

        self::assertSame(200, $response->getStatusCode());
        self::assertCount(1, $this->tokenRepository->records);
        $token = $this->tokenRepository->records[0];
        self::assertSame('HERO', $token->username);
        self::assertSame(TokenPurpose::PasswordReset, $token->purpose);
        $body = (string) $response->getBody();
        self::assertStringContainsString('"status":"ok"', $body);
        self::assertStringNotContainsString($token->tokenHash, $body);
    }

    public function testPasswordResetWithBadTokenIsRejectedAndVerifierUnchanged(): void
    {
        $app = $this->makeApp();
        $before = $this->accounts->addAccount(7, 'Hero', 'oldpass123');

        $response = $this->post($app, '/auth/password/reset', [
            'username' => 'Hero',
            'token' => 'not-a-real-token',
            'password' => 'brandnew1234',
            'cf-turnstile-response' => 'widget-token',
        ]);

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('"error":"invalid_token"', (string) $response->getBody());
        $after = $this->accounts->byUsername['HERO'] ?? null;
        self::assertNotNull($after);
        self::assertSame($before->salt, $after->salt);
        self::assertSame($before->verifier, $after->verifier);
    }

    public function testPasswordResetWithValidTokenChangesVerifierAndDestroysSessions(): void
    {
        $app = $this->makeApp();
        $this->accounts->addAccount(7, 'Hero', 'oldpass123');
        $rawToken = 'reset-raw-token-1';
        $this->tokenRepository->save(
            'HERO',
            TokenPurpose::PasswordReset,
            $this->tokenService->hash($rawToken),
            $this->now->modify('+30 minutes'),
        );
        $this->sessionService->create(7, 'password');
        self::assertSame(1, $this->sessionRepository->count());

        $response = $this->post($app, '/auth/password/reset', [
            'username' => 'Hero',
            'token' => $rawToken,
            'password' => 'brandnew1234',
            'cf-turnstile-response' => 'widget-token',
        ]);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"status":"ok"', (string) $response->getBody());
        $after = $this->accounts->byUsername['HERO'] ?? null;
        self::assertNotNull($after);
        self::assertTrue(Srp6Verifier::verify('HERO', 'brandnew1234', $after->salt, $after->verifier));
        self::assertFalse(Srp6Verifier::verify('HERO', 'oldpass123', $after->salt, $after->verifier));
        $consumed = $this->tokenRepository->records[0];
        self::assertNotNull($consumed->consumedAt);
        self::assertSame(0, $this->sessionRepository->count());
        self::assertCount(1, $this->accounts->savedVerifiers);
        $saved = $this->accounts->savedVerifiers[0];
        self::assertSame(7, $saved['accountId']);
        self::assertSame(Srp6Verifier::SALT_LENGTH, strlen($saved['salt']));
        self::assertSame(Srp6Verifier::VERIFIER_LENGTH, strlen($saved['verifier']));
    }

    public function testPasswordResetPagePassesTokenToTemplate(): void
    {
        $app = $this->makeApp();

        $response = $this->get($app, '/auth/password/reset?token=abc123');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('auth/reset.twig', $this->lastTemplate);
        self::assertSame('abc123', $this->lastPageData['reset_token'] ?? null);
    }

    public function testPasswordResetConsumeFailureDoesNotSaveVerifier(): void
    {
        $app = $this->makeApp();
        $before = $this->accounts->addAccount(7, 'Hero', 'oldpass123');
        $rawToken = 'reset-raw-token-race';
        $this->tokenRepository->save(
            'HERO',
            TokenPurpose::PasswordReset,
            $this->tokenService->hash($rawToken),
            $this->now->modify('+30 minutes'),
        );
        $this->tokenRepository->consumeReturnsFalse = true;

        $response = $this->post($app, '/auth/password/reset', [
            'token' => $rawToken,
            'password' => 'brandnew1234',
            'cf-turnstile-response' => 'widget-token',
        ]);

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('"error":"invalid_token"', (string) $response->getBody());
        self::assertSame([], $this->accounts->savedVerifiers);
        $after = $this->accounts->byUsername['HERO'] ?? null;
        self::assertNotNull($after);
        self::assertSame($before->verifier, $after->verifier);
    }

    public function testPasswordResetWithInvalidPasswordDoesNotConsumeToken(): void
    {
        $app = $this->makeApp();
        $this->accounts->addAccount(7, 'Hero', 'oldpass123');
        $rawToken = 'reset-raw-token-keep';
        $this->tokenRepository->save(
            'HERO',
            TokenPurpose::PasswordReset,
            $this->tokenService->hash($rawToken),
            $this->now->modify('+30 minutes'),
        );

        $response = $this->post($app, '/auth/password/reset', [
            'token' => $rawToken,
            'password' => str_repeat('a', 17),
            'cf-turnstile-response' => 'widget-token',
        ]);

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('"error":"invalid_password"', (string) $response->getBody());
        $record = $this->tokenRepository->records[0];
        self::assertNull($record->consumedAt);
        self::assertSame([], $this->accounts->savedVerifiers);
    }

    public function testPasswordResetRequestSupersedesEarlierToken(): void
    {
        $app = $this->makeApp();
        $this->accounts->addAccount(7, 'Hero', 'oldpass123');

        $this->post($app, '/auth/password/request-reset', [
            'username' => 'Hero',
            'cf-turnstile-response' => 'widget-token',
        ]);
        $this->post($app, '/auth/password/request-reset', [
            'username' => 'Hero',
            'cf-turnstile-response' => 'widget-token',
        ]);

        self::assertCount(1, $this->tokenRepository->records);
        $token = $this->tokenRepository->records[0];
        self::assertSame(TokenPurpose::PasswordReset, $token->purpose);
    }

    public function testPasswordResetMailSentOnlyToStoredEmailWhenAccountFound(): void
    {
        $mailer = new FakeMailer();
        $app = $this->makeApp(
            mailer: $mailer,
            storedEmailLookup: static fn (string $username): ?string => $username === 'HERO'
                ? 'victim-stored@example.com'
                : null,
        );

        $unknown = $this->post($app, '/auth/password/request-reset', [
            'username' => 'Ghost',
            'email' => 'attacker@example.com',
            'cf-turnstile-response' => 'widget-token',
        ]);
        self::assertSame(200, $unknown->getStatusCode());
        self::assertCount(0, $mailer->sent);

        $this->accounts->addAccount(7, 'Hero', 'oldpass123');
        $known = $this->post($app, '/auth/password/request-reset', [
            'username' => 'Hero',
            'email' => 'attacker@example.com',
            'cf-turnstile-response' => 'widget-token',
        ]);

        self::assertSame($unknown->getStatusCode(), $known->getStatusCode());
        self::assertSame((string) $unknown->getBody(), (string) $known->getBody());
        self::assertCount(1, $mailer->sent);
        $email = $mailer->sent[0];
        self::assertSame('victim-stored@example.com', $email->to);
        self::assertStringNotContainsString('attacker@example.com', $email->to);
        self::assertStringContainsString('/auth/password/reset?token=', $email->textBody);
        self::assertStringNotContainsString($email->textBody, (string) $known->getBody());
    }

    public function testPasswordResetWithAttackerEmailAndVictimUsernameSendsNothingWithoutStoredEmail(): void
    {
        $mailer = new FakeMailer();
        $app = $this->makeApp(mailer: $mailer);
        $this->accounts->addAccount(7, 'Hero', 'oldpass123');

        $response = $this->post($app, '/auth/password/request-reset', [
            'username' => 'Hero',
            'email' => 'attacker@example.com',
            'cf-turnstile-response' => 'widget-token',
        ]);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"status":"ok"', (string) $response->getBody());
        self::assertCount(0, $mailer->sent);
        self::assertCount(1, $this->tokenRepository->records);
    }

    public function testPasswordResetMailFailureIsSwallowedWithGenericAnswer(): void
    {
        $mailer = new FakeMailer();
        $mailer->throwsOnSend = true;
        $app = $this->makeApp(
            mailer: $mailer,
            storedEmailLookup: static fn (string $username): string => 'hero@example.com',
        );
        $this->accounts->addAccount(7, 'Hero', 'oldpass123');

        $response = $this->post($app, '/auth/password/request-reset', [
            'username' => 'Hero',
            'email' => 'hero@example.com',
            'cf-turnstile-response' => 'widget-token',
        ]);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"status":"ok"', (string) $response->getBody());
        self::assertCount(1, $this->tokenRepository->records);
    }

    public function testPasswordResetCompletedRecordsEvent(): void
    {
        $events = new FakeSecurityEventRepository();
        $app = $this->makeApp(securityEvents: $events);
        $this->accounts->addAccount(7, 'Hero', 'oldpass123');
        $this->tokenRepository->save(
            'HERO',
            TokenPurpose::PasswordReset,
            $this->tokenService->hash('reset-raw-token-1'),
            $this->now->modify('+30 minutes'),
        );
        $this->sessionService->create(7, 'password');

        $response = $this->post($app, '/auth/password/reset', [
            'username' => 'Hero',
            'token' => 'reset-raw-token-1',
            'password' => 'brandnew1234',
            'cf-turnstile-response' => 'widget-token',
        ], remoteAddr: '198.51.100.8', userAgent: 'TestBrowser/1.0');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([
            [
                'accountId' => 7,
                'canonicalUsername' => 'HERO',
                'eventType' => SecurityEventType::PasswordResetCompleted,
                'authMethod' => null,
                'ipAddress' => '198.51.100.8',
                'userAgent' => 'TestBrowser/1.0',
            ],
        ], $events->records);
    }

    public function testResetRequestUnknownUserStill200WithNoTokenSavedAndNoMail(): void
    {
        $mailer = new FakeMailer();
        $events = new FakeSecurityEventRepository();
        $app = $this->makeApp(mailer: $mailer, securityEvents: $events);

        $response = $this->post($app, '/auth/password/request-reset', [
            'username' => 'Ghost',
            'cf-turnstile-response' => 'widget-token',
        ]);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"status":"ok"', (string) $response->getBody());
        self::assertSame([], $this->tokenRepository->records);
        self::assertSame([], $mailer->sent);
        self::assertSame([], $events->records);
        self::assertSame([
            ['username' => 'GHOST', 'purpose' => TokenPurpose::PasswordReset],
        ], $this->tokenRepository->deleteActiveForUsernameCalls);
    }
}
