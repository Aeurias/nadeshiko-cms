<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\Auth\SecurityEventType;
use App\Session\CsrfService;
use App\Tests\App\Support\PasswordChangeHandlerTestCase;

/**
 * Authenticated password change: session gate, CSRF gate order,
 * current-password verification, policy and confirmation checks,
 * verifier rotation, other-session revocation, step-up marking
 * and security events.
 */
final class PasswordChangeHandlerTest extends PasswordChangeHandlerTestCase
{
    public function testUnauthenticatedShowAnswers401(): void
    {
        $response = $this->app->handle($this->getRequest('/auth/password/change'));

        self::assertSame(401, $response->getStatusCode());
        self::assertStringContainsString('"error":"authentication_required"', (string) $response->getBody());
        self::assertSame('', $this->lastTemplate);
    }

    public function testAuthenticatedShowRendersPasswordChangeForm(): void
    {
        $created = $this->sessionService->create(self::ACCOUNT_ID, 'password');

        $response = $this->app->handle(
            $this->getRequest('/auth/password/change', $this->sessionCookies($created)),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('auth/password-change.twig', $this->lastTemplate);
        self::assertNotSame('', $this->lastPageData['csrf_token'] ?? null);
    }

    public function testUnauthenticatedChangeAnswers401WithValidPreAuthCsrf(): void
    {
        $csrfToken = $this->csrfService->issuePreAuthToken();

        $response = $this->app->handle($this->postRequest(
            '/auth/password/change',
            [CsrfService::COOKIE_NAME => $this->csrfService->preAuthCookieValue($csrfToken)],
            [
                '_csrf' => $csrfToken,
                'current_password' => self::CURRENT_PASSWORD,
                'password' => self::NEW_PASSWORD,
                'password_confirmation' => self::NEW_PASSWORD,
            ],
        ));

        self::assertSame(401, $response->getStatusCode());
        self::assertStringContainsString('"error":"authentication_required"', (string) $response->getBody());
        self::assertSame([], $this->accounts->savedVerifiers);
        self::assertSame([], $this->securityEvents->records);
        self::assertSame(0, $this->accounts->findByIdCalls);
    }

    public function testClaimRestrictedSessionIsRefusedBeforeRepositoryCalls(): void
    {
        $created = $this->sessionService->create(self::ACCOUNT_ID, 'password', claimRestricted: true);
        $other = $this->sessionService->create(self::ACCOUNT_ID, 'password');

        $show = $this->app->handle(
            $this->getRequest('/auth/password/change', $this->sessionCookies($created)),
        );
        self::assertSame(403, $show->getStatusCode());
        self::assertStringContainsString('"error":"claim_required"', (string) $show->getBody());
        self::assertSame('', $this->lastTemplate);

        $response = $this->changeRequest($created, [
            'current_password' => self::CURRENT_PASSWORD,
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ]);

        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString('"error":"claim_required"', (string) $response->getBody());
        self::assertSame(0, $this->accounts->findByIdCalls);
        self::assertSame([], $this->accounts->savedVerifiers);
        self::assertSame([], $this->securityEvents->records);
        self::assertNotNull($this->sessionService->find($other->rawToken));
    }

    public function testWrongCurrentPasswordAnswers400AndLeavesVerifierUnchanged(): void
    {
        $created = $this->sessionService->create(self::ACCOUNT_ID, 'password');
        $other = $this->sessionService->create(self::ACCOUNT_ID, 'password');
        $before = $this->accounts->findById(self::ACCOUNT_ID);
        self::assertNotNull($before);

        $response = $this->changeRequest($created, [
            'current_password' => 'not-the-current',
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ]);

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('"error":"invalid_credentials"', (string) $response->getBody());
        self::assertSame([], $this->accounts->savedVerifiers);

        $after = $this->accounts->findById(self::ACCOUNT_ID);
        self::assertNotNull($after);
        self::assertSame($before->salt, $after->salt);
        self::assertSame($before->verifier, $after->verifier);
        self::assertNotNull($this->sessionService->find($other->rawToken));

        self::assertCount(1, $this->securityEvents->records);
        $event = $this->securityEvents->records[0] ?? null;
        self::assertNotNull($event);
        self::assertSame(SecurityEventType::LoginFailure, $event['eventType']);
        self::assertSame('password-change', $event['authMethod']);
        self::assertSame(self::ACCOUNT_ID, $event['accountId']);
        self::assertSame(self::CANONICAL_USERNAME, $event['canonicalUsername']);
    }

    public function testPolicyViolationAnswers400AndLeavesVerifierUnchanged(): void
    {
        $created = $this->sessionService->create(self::ACCOUNT_ID, 'password');
        $before = $this->accounts->findById(self::ACCOUNT_ID);
        self::assertNotNull($before);

        $response = $this->changeRequest($created, [
            'current_password' => self::CURRENT_PASSWORD,
            'password' => 'short',
            'password_confirmation' => 'short',
        ]);

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('"error":"invalid_password"', (string) $response->getBody());
        self::assertStringContainsString('password_too_short', (string) $response->getBody());
        self::assertSame([], $this->accounts->savedVerifiers);

        $after = $this->accounts->findById(self::ACCOUNT_ID);
        self::assertNotNull($after);
        self::assertSame($before->salt, $after->salt);
        self::assertSame($before->verifier, $after->verifier);
    }

    public function testConfirmationMismatchAnswers400AndLeavesVerifierUnchanged(): void
    {
        $created = $this->sessionService->create(self::ACCOUNT_ID, 'password');
        $before = $this->accounts->findById(self::ACCOUNT_ID);
        self::assertNotNull($before);

        $response = $this->changeRequest($created, [
            'current_password' => self::CURRENT_PASSWORD,
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => 'new-secret-00',
        ]);

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString(
            '"error":"password_confirmation_mismatch"',
            (string) $response->getBody(),
        );
        self::assertSame([], $this->accounts->savedVerifiers);

        $after = $this->accounts->findById(self::ACCOUNT_ID);
        self::assertNotNull($after);
        self::assertSame($before->verifier, $after->verifier);
    }

    public function testWrongCsrfAnswers400BeforeAnyRepositoryCallAndMakesNoWrites(): void
    {
        $created = $this->sessionService->create(self::ACCOUNT_ID, 'password');
        $other = $this->sessionService->create(self::ACCOUNT_ID, 'password');
        $before = $this->accounts->byUsername[self::CANONICAL_USERNAME] ?? null;
        self::assertNotNull($before);

        $response = $this->app->handle($this->postRequest(
            '/auth/password/change',
            $this->sessionCookies($created),
            [
                '_csrf' => 'wrong-token',
                'current_password' => self::CURRENT_PASSWORD,
                'password' => self::NEW_PASSWORD,
                'password_confirmation' => self::NEW_PASSWORD,
            ],
        ));

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('"error":"csrf_failed"', (string) $response->getBody());
        self::assertSame(0, $this->accounts->findByIdCalls);
        self::assertSame([], $this->accounts->savedVerifiers);
        self::assertSame([], $this->securityEvents->records);

        $after = $this->accounts->byUsername[self::CANONICAL_USERNAME] ?? null;
        self::assertNotNull($after);
        self::assertSame($before->salt, $after->salt);
        self::assertSame($before->verifier, $after->verifier);
        self::assertNotNull($this->sessionService->find($other->rawToken));
    }

    public function testSessionForMissingAccountAnswers401InvalidCredentials(): void
    {
        $created = $this->sessionService->create(999, 'password');

        $response = $this->changeRequest($created, [
            'current_password' => self::CURRENT_PASSWORD,
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ]);

        self::assertSame(401, $response->getStatusCode());
        self::assertStringContainsString('"error":"invalid_credentials"', (string) $response->getBody());
        self::assertSame([], $this->accounts->savedVerifiers);
    }

}
