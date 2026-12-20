<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\Auth\SecurityEventType;
use App\Session\SessionService;

final class SteamAuthLinkTest extends SteamAuthTestCase
{
    public function testBannedAccountCanStillLinkSteamIdentityWhileSignedIn(): void
    {
        $bans = new SteamFakeWebsiteBans(true);
        $this->buildScenario($bans);
        $created = $this->sessions->create(99, 'password', false, '127.0.0.1', 'SteamAuthHandlerTest/1.0');
        $this->sessions->markStepUp($created->rawToken);

        $response = $this->callbackRequestWithValidState($created->rawToken);

        self::assertSame(303, $response->getStatusCode());
        self::assertSame(1, $this->sessionRepository->count(), 'Linking must not mint a second session.');
        $identity = $this->identities->findByProvider('steam', self::STEAM_ID);
        self::assertNotNull($identity);
        self::assertSame(99, $identity->accountId, 'The ban gate must not run on the linking path.');
        self::assertSame(0, $bans->checks);
    }

    public function testCallbackWhileSignedInLinksIdentityWithoutCreatingSession(): void
    {
        $this->buildScenario();
        $created = $this->sessions->create(99, 'password', false, '127.0.0.1', 'SteamAuthHandlerTest/1.0');
        $this->sessions->markStepUp($created->rawToken);

        $response = $this->callbackRequestWithValidState($created->rawToken);

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/profile/sign-in-methods', $response->getHeaderLine('Location'));
        self::assertSame(1, $this->sessionRepository->count(), 'Linking must not mint a second session.');
        self::assertNull(
            $this->cookieValue($response, SessionService::COOKIE_NAME),
            'Linking must not issue a new session cookie.',
        );

        $identity = $this->identities->findByProvider('steam', self::STEAM_ID);
        self::assertNotNull($identity);
        self::assertSame(99, $identity->accountId);
        self::assertNull($identity->email, 'Steam provides no email address to store.');

        self::assertCount(1, $this->securityEvents->recorded);
        $event = $this->securityEvents->recorded[0];
        self::assertSame(99, $event['accountId']);
        self::assertSame(SecurityEventType::OauthLinked, $event['type']);
        self::assertSame('oauth:steam', $event['authMethod']);
    }

    public function testCallbackWhileSignedInRefusesToLinkWithoutFreshStepUp(): void
    {
        $this->buildScenario();
        $created = $this->sessions->create(99, 'password', false, '127.0.0.1', 'SteamAuthHandlerTest/1.0');

        $response = $this->callbackRequestWithValidState($created->rawToken);

        $this->assertGenericFailure($response);
        self::assertSame(1, $this->sessionRepository->count());
        self::assertNull(
            $this->identities->findByProvider('steam', self::STEAM_ID),
            'A link without a fresh step-up must not create an identity.',
        );
        self::assertCount(1, $this->securityEvents->recorded);
        self::assertSame(SecurityEventType::LoginFailure, $this->securityEvents->recorded[0]['type']);
        self::assertSame('steam', $this->securityEvents->recorded[0]['authMethod']);
    }

    public function testCallbackWhileSignedInRefusesToLinkIdentityOwnedByAnotherAccount(): void
    {
        $this->buildScenario();
        $this->identities->linkAccount('steam', self::STEAM_ID, 42, null);
        $created = $this->sessions->create(99, 'password', false, '127.0.0.1', 'SteamAuthHandlerTest/1.0');
        $this->sessions->markStepUp($created->rawToken);

        $response = $this->callbackRequestWithValidState($created->rawToken);

        $this->assertGenericFailure($response);
        self::assertSame(1, $this->sessionRepository->count());
        $identity = $this->identities->findByProvider('steam', self::STEAM_ID);
        self::assertNotNull($identity);
        self::assertSame(42, $identity->accountId, 'An identity must never move to another account silently.');
        self::assertCount(1, $this->securityEvents->recorded);
        self::assertSame(SecurityEventType::LoginFailure, $this->securityEvents->recorded[0]['type']);
    }
}
