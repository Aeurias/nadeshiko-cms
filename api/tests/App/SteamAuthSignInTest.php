<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\App\Http\AuthPageRenderer;
use App\App\Http\SteamAuthHandler;
use App\Auth\SecurityEventType;
use App\Session\CsrfService;
use App\Session\SessionService;

final class SteamAuthSignInTest extends SteamAuthTestCase
{
    public function testCallbackWithLinkedIdentityCreatesSessionAndRedirects(): void
    {
        $this->buildScenario();
        $this->identities->linkAccount('steam', self::STEAM_ID, 42, null);

        $response = $this->callbackRequestWithValidState();

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/profile', $response->getHeaderLine('Location'));
        self::assertSame(1, $this->sessionRepository->count());
        self::assertSame('check_authentication', $this->lastTransportFields['openid.mode']);
        self::assertSame(
            'https://steamcommunity.com/openid/id/' . self::STEAM_ID,
            $this->lastTransportFields['openid.claimed_id'],
        );

        $rawSessionToken = $this->cookieValue($response, SessionService::COOKIE_NAME);
        self::assertNotNull($rawSessionToken);
        $session = $this->sessions->find($rawSessionToken);
        self::assertNotNull($session);
        self::assertSame(42, $session->accountId);
        self::assertSame('oauth:steam', $session->authMethod);
        self::assertFalse($session->claimRestricted);

        $sessionCookie = $this->cookieHeaderLine($response, SessionService::COOKIE_NAME);
        self::assertStringContainsString('Path=/', $sessionCookie);
        self::assertStringContainsString('Secure', $sessionCookie);
        self::assertStringContainsString('HttpOnly', $sessionCookie);
        self::assertStringContainsString('SameSite=Lax', $sessionCookie);

        $csrfCookie = $this->cookieHeaderLine($response, CsrfService::SESSION_CSRF_COOKIE_NAME);
        self::assertNotSame('', $csrfCookie, 'Steam login must refresh the session CSRF cookie like password login.');

        $identity = $this->identities->findByProvider('steam', self::STEAM_ID);
        self::assertNotNull($identity);
        self::assertNotNull($identity->lastLoginAt, 'A Steam sign-in must touch last_login_at.');

        self::assertCount(1, $this->securityEvents->recorded);
        $event = $this->securityEvents->recorded[0];
        self::assertSame(42, $event['accountId']);
        self::assertSame(SecurityEventType::LoginSuccess, $event['type']);
        self::assertSame('oauth:steam', $event['authMethod']);
        self::assertSame('127.0.0.1', $event['ipAddress'], 'Steam sign-in events must record the client IP.');
    }

    public function testBannedAccountCannotSignInThroughSteam(): void
    {
        $bans = new SteamFakeWebsiteBans(true);
        $this->buildScenario($bans);
        $this->identities->linkAccount('steam', self::STEAM_ID, 42, null);
        $existing = $this->sessions->create(42, 'password', false, '127.0.0.1', 'SteamAuthHandlerTest/1.0');

        $response = $this->callbackRequestWithValidState();

        $this->assertGenericFailure($response);
        self::assertSame(0, $this->sessionRepository->count(), 'A ban must end the account sessions and mint none.');
        self::assertNull($this->sessions->find($existing->rawToken));
        self::assertCount(1, $this->securityEvents->recorded);
        self::assertSame(SecurityEventType::LoginFailure, $this->securityEvents->recorded[0]['type']);
        self::assertSame(42, $this->securityEvents->recorded[0]['accountId']);
        self::assertSame('oauth:steam', $this->securityEvents->recorded[0]['authMethod']);
        self::assertSame('127.0.0.1', $this->securityEvents->recorded[0]['ipAddress']);
        self::assertSame(1, $bans->checks);
    }

    public function testCallbackWithLinkedIdentityAndUnverifiedCmsAccountCreatesClaimRestrictedSession(): void
    {
        $this->buildScenario();
        $this->identities->linkAccount('steam', self::STEAM_ID, 42, null);

        $csrf = new CsrfService(static fn (): string => 'test-app-key');
        $handler = new SteamAuthHandler(
            $this->makeSteamProvider(),
            $this->states,
            $this->identities,
            $this->sessions,
            new AuthPageRenderer($csrf),
            $this->securityEvents,
            new SteamFakeCmsAccountRepository(false),
            clock: $this->fixedClock(),
        );
        $this->app = $this->makeApp($handler);

        $response = $this->callbackRequestWithValidState();

        self::assertSame(303, $response->getStatusCode());
        $rawSessionToken = $this->cookieValue($response, SessionService::COOKIE_NAME);
        self::assertNotNull($rawSessionToken);
        $session = $this->sessions->find($rawSessionToken);
        self::assertNotNull($session);
        self::assertTrue($session->claimRestricted, 'Unverified CMS accounts must get a claim-restricted Steam session.');
    }
}
