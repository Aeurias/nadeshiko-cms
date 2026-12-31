<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\Auth\SecurityEventType;
use App\Auth\Srp6Verifier;
use App\Session\CsrfService;
use App\Session\SessionService;
use App\Tests\App\Support\FakeWebsiteBans;
use App\Tests\App\Support\PasswordChangeHandlerTestCase;
use Slim\Psr7\Factory\ResponseFactory;

/**
 * Authenticated password change: session gate, CSRF gate order,
 * current-password verification, policy and confirmation checks,
 * verifier rotation, other-session revocation, step-up marking
 * and security events.
 */
final class PasswordChangeSessionSecurityTest extends PasswordChangeHandlerTestCase
{
    public function testSuccessRotatesVerifierRevokesOtherSessionsMarksStepUpAndRecordsEvent(): void
    {
        $created = $this->sessionService->create(self::ACCOUNT_ID, 'password');
        $other = $this->sessionService->create(self::ACCOUNT_ID, 'password');

        $response = $this->changeRequest($created, [
            'current_password' => self::CURRENT_PASSWORD,
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ]);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"status":"ok"', (string) $response->getBody());

        self::assertCount(1, $this->accounts->savedVerifiers);
        $saved = $this->accounts->savedVerifiers[0] ?? null;
        self::assertNotNull($saved);
        self::assertSame(self::ACCOUNT_ID, $saved['accountId']);

        $account = $this->accounts->findById(self::ACCOUNT_ID);
        self::assertNotNull($account);
        self::assertSame($saved['salt'], $account->salt);
        self::assertSame($saved['verifier'], $account->verifier);
        self::assertTrue(Srp6Verifier::verify(
            self::CANONICAL_USERNAME,
            self::NEW_PASSWORD,
            $account->salt,
            $account->verifier,
        ));
        self::assertFalse(Srp6Verifier::verify(
            self::CANONICAL_USERNAME,
            self::CURRENT_PASSWORD,
            $account->salt,
            $account->verifier,
        ));

        self::assertNull($this->sessionService->find($other->rawToken));
        self::assertNull($this->sessionService->find($created->rawToken));
        $newSessionToken = $this->cookieValue($response, SessionService::COOKIE_NAME);
        self::assertNotSame('', $newSessionToken);
        self::assertNotSame($created->rawToken, $newSessionToken);
        $current = $this->sessionService->find($newSessionToken);
        self::assertNotNull($current);
        self::assertNotNull($current->stepUpAt);

        self::assertCount(1, $this->securityEvents->records);
        $event = $this->securityEvents->records[0] ?? null;
        self::assertNotNull($event);
        self::assertSame(SecurityEventType::PasswordChanged, $event['eventType']);
        self::assertSame(self::ACCOUNT_ID, $event['accountId']);
        self::assertSame('password-change', $event['authMethod']);
    }

    public function testSuccessSetsRotatedSessionCsrfCookieForTheNextPageLoad(): void
    {
        $created = $this->sessionService->create(self::ACCOUNT_ID, 'password');

        $response = $this->changeRequest($created, [
            'current_password' => self::CURRENT_PASSWORD,
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ]);

        self::assertSame(200, $response->getStatusCode());
        $payload = json_decode((string) $response->getBody(), true);
        self::assertIsArray($payload);
        $rotated = $payload['csrf_token'] ?? null;
        self::assertIsString($rotated);
        self::assertNotSame($created->rawCsrfToken, $rotated);

        $cookie = $this->cookieHeader($response, CsrfService::SESSION_CSRF_COOKIE_NAME);
        self::assertStringStartsWith(CsrfService::SESSION_CSRF_COOKIE_NAME . '=' . $rotated . ';', $cookie);
        self::assertStringContainsString(
            'Expires=' . $this->httpDate($created->record->absoluteExpiresAt->getTimestamp()),
            $cookie,
        );
        self::assertStringContainsString('Path=/; Secure; HttpOnly; SameSite=Lax', $cookie);

        $newSessionToken = $this->cookieValue($response, SessionService::COOKIE_NAME);
        self::assertNotSame('', $newSessionToken);
        self::assertNotSame($created->rawToken, $newSessionToken);
        $show = $this->app->handle($this->getRequest('/auth/password/change', [
            SessionService::COOKIE_NAME => $newSessionToken,
            CsrfService::SESSION_CSRF_COOKIE_NAME => $rotated,
        ]));
        self::assertSame(200, $show->getStatusCode());
        self::assertSame($rotated, $this->lastPageData['csrf_token'] ?? null);
    }

    public function testBannedAccountIsRefusedAndItsSessionsAreDestroyed(): void
    {
        $created = $this->sessionService->create(self::ACCOUNT_ID, 'password');
        $other = $this->sessionService->create(self::ACCOUNT_ID, 'password');

        $response = $this->handlerWithBans(new FakeWebsiteBans(true))->change(
            $this->postRequest('/auth/password/change', $this->sessionCookies($created), [
                '_csrf' => $created->rawCsrfToken,
                'current_password' => self::CURRENT_PASSWORD,
                'password' => self::NEW_PASSWORD,
                'password_confirmation' => self::NEW_PASSWORD,
            ]),
            (new ResponseFactory())->createResponse(),
        );

        self::assertSame(401, $response->getStatusCode());
        self::assertStringContainsString('"error":"authentication_required"', (string) $response->getBody());
        self::assertNull($this->sessionService->find($created->rawToken));
        self::assertNull($this->sessionService->find($other->rawToken));
        self::assertSame([], $this->accounts->savedVerifiers);
        self::assertSame([], $this->securityEvents->records);
    }

    public function testUnbannedAccountStillReachesPasswordChange(): void
    {
        $created = $this->sessionService->create(self::ACCOUNT_ID, 'password');

        $response = $this->handlerWithBans(new FakeWebsiteBans(false))->change(
            $this->postRequest('/auth/password/change', $this->sessionCookies($created), [
                '_csrf' => $created->rawCsrfToken,
                'current_password' => self::CURRENT_PASSWORD,
                'password' => self::NEW_PASSWORD,
                'password_confirmation' => self::NEW_PASSWORD,
            ]),
            (new ResponseFactory())->createResponse(),
        );

        self::assertSame(200, $response->getStatusCode());
        $newSessionToken = $this->cookieValue($response, SessionService::COOKIE_NAME);
        self::assertNotSame('', $newSessionToken);
        self::assertNull($this->sessionService->find($created->rawToken));
        $stored = $this->sessionService->find($newSessionToken);
        self::assertNotNull($stored);
        self::assertNotNull($stored->stepUpAt);
    }

}
