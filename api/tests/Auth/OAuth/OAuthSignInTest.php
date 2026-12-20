<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth\OAuth;

use App\App\Http\AuthPageRenderer;
use App\App\Http\OAuthHandler;
use App\Auth\SecurityEventType;
use App\Session\CsrfService;
use App\Session\SessionService;

final class OAuthSignInTest extends OAuthHandlerTestCase
{
    public function testCallbackWithLinkedIdentityCreatesSessionAndRedirects(): void
    {
        $this->buildScenario();
        $this->identities->linkAccount('google', 'sub-123', 42, 'user@example.com');

        $response = $this->callbackRequestWithValidState('google', 'code-abc');

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/profile', $response->getHeaderLine('Location'));
        self::assertSame(1, $this->sessionRepository->count());

        $rawSessionToken = $this->cookieValue($response, SessionService::COOKIE_NAME);
        self::assertNotNull($rawSessionToken);
        $session = $this->sessions->find($rawSessionToken);
        self::assertNotNull($session);
        self::assertSame(42, $session->accountId);
        self::assertSame('oauth:google', $session->authMethod);

        $sessionCookie = $this->cookieHeaderLine($response, SessionService::COOKIE_NAME);
        self::assertStringContainsString('Path=/', $sessionCookie);
        self::assertStringContainsString('Secure', $sessionCookie);
        self::assertStringContainsString('HttpOnly', $sessionCookie);
        self::assertStringContainsString('SameSite=Lax', $sessionCookie);

        $csrfCookie = $this->cookieHeaderLine($response, CsrfService::SESSION_CSRF_COOKIE_NAME);
        self::assertNotSame('', $csrfCookie, 'OAuth login must refresh the session CSRF cookie like password login.');

        $identity = $this->identities->findByProvider('google', 'sub-123');
        self::assertNotNull($identity);
        self::assertNotNull($identity->lastLoginAt, 'A provider sign-in must touch last_login_at.');

        self::assertCount(1, $this->securityEvents->recorded);
        $event = $this->securityEvents->recorded[0];
        self::assertSame(42, $event['accountId']);
        self::assertSame(SecurityEventType::LoginSuccess, $event['type']);
        self::assertSame('oauth:google', $event['authMethod']);
    }

    public function testBannedAccountCannotSignInThroughOAuth(): void
    {
        $bans = new FakeOAuthWebsiteBans(true);
        $this->buildScenario($bans);
        $this->identities->linkAccount('google', 'sub-123', 42, 'user@example.com');
        $existing = $this->sessions->create(42, 'password', false, '127.0.0.1', 'OAuthHandlerTest/1.0');

        $response = $this->callbackRequestWithValidState('google', 'code-abc');

        $this->assertGenericFailure($response);
        self::assertSame(0, $this->sessionRepository->count(), 'A ban must end the account sessions and mint none.');
        self::assertNull($this->sessions->find($existing->rawToken));
        self::assertCount(1, $this->securityEvents->recorded);
        self::assertSame(SecurityEventType::LoginFailure, $this->securityEvents->recorded[0]['type']);
        self::assertSame(42, $this->securityEvents->recorded[0]['accountId']);
        self::assertSame('oauth:google', $this->securityEvents->recorded[0]['authMethod']);
        self::assertSame(1, $bans->checks);
    }

    public function testCallbackWithLinkedIdentityAndUnverifiedCmsAccountCreatesClaimRestrictedSession(): void
    {
        $this->buildScenario();
        $this->identities->linkAccount('google', 'sub-123', 42, 'user@example.com');

        $csrf = new CsrfService(static fn (): string => 'test-app-key');
        $handler = new OAuthHandler(
            ['google' => $this->provider],
            $this->states,
            $this->identities,
            new FakeAccountRepository(),
            $this->sessions,
            $csrf,
            new AuthPageRenderer($csrf),
            $this->securityEvents,
            new FakeCmsAccountRepository(false),
        );
        $this->app = $this->makeApp($handler);

        $response = $this->callbackRequestWithValidState('google', 'code-abc');

        self::assertSame(303, $response->getStatusCode());
        $rawSessionToken = $this->cookieValue($response, SessionService::COOKIE_NAME);
        self::assertNotNull($rawSessionToken);
        $session = $this->sessions->find($rawSessionToken);
        self::assertNotNull($session);
        self::assertTrue($session->claimRestricted, 'Unverified CMS accounts must get a claim-restricted OAuth session.');
    }
}
