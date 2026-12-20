<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth\OAuth;

use App\Auth\SecurityEventType;

final class OAuthLinkTest extends OAuthHandlerTestCase
{
    public function testBannedAccountCanStillLinkProviderWhileSignedIn(): void
    {
        $bans = new FakeOAuthWebsiteBans(true);
        $this->buildScenario($bans);
        $created = $this->sessions->create(99, 'password', false, '127.0.0.1', 'OAuthHandlerTest/1.0');
        $this->sessions->markStepUp($created->rawToken);

        $response = $this->callbackRequestWithValidState('google', 'code-abc', $created->rawToken);

        self::assertSame(303, $response->getStatusCode());
        self::assertSame(1, $this->sessionRepository->count(), 'Linking must not mint a second session.');
        $identity = $this->identities->findByProvider('google', 'sub-123');
        self::assertNotNull($identity);
        self::assertSame(99, $identity->accountId, 'The ban gate must not run on the linking path.');
        self::assertSame(0, $bans->checks);
    }

    public function testCallbackWhileSignedInRefusesToLinkIdentityOwnedByAnotherAccount(): void
    {
        $this->buildScenario();
        $this->identities->linkAccount('google', 'sub-123', 42, 'old@example.com');
        $created = $this->sessions->create(99, 'password', false, '127.0.0.1', 'OAuthHandlerTest/1.0');
        $this->sessions->markStepUp($created->rawToken);

        $response = $this->callbackRequestWithValidState('google', 'code-abc', $created->rawToken);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(1, $this->sessionRepository->count(), 'Refused linking must not mint a second session.');

        $identity = $this->identities->findByProvider('google', 'sub-123');
        self::assertNotNull($identity);
        self::assertSame(42, $identity->accountId, 'An identity must never move to another account silently.');
        self::assertSame([], $this->securityEvents->recorded, 'A refused link while signed in is not a sign-in failure.');
    }

    public function testCallbackWhileSignedInWithoutStepUpRecordsNoLoginFailure(): void
    {
        $this->buildScenario();
        $this->identities->linkAccount('google', 'sub-123', 42, 'old@example.com');
        $created = $this->sessions->create(99, 'password', false, '127.0.0.1', 'OAuthHandlerTest/1.0');

        $response = $this->callbackRequestWithValidState('google', 'code-abc', $created->rawToken);

        $this->assertGenericFailure($response);
        self::assertSame([], $this->securityEvents->recorded);
    }

    public function testCallbackWhileSignedInLinksUnlinkedIdentityAfterStepUp(): void
    {
        $this->buildScenario();
        $created = $this->sessions->create(99, 'password', false, '127.0.0.1', 'OAuthHandlerTest/1.0');
        $this->sessions->markStepUp($created->rawToken);

        $response = $this->callbackRequestWithValidState('google', 'code-abc', $created->rawToken);

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/profile/sign-in-methods', $response->getHeaderLine('Location'));
        self::assertSame(1, $this->sessionRepository->count(), 'Linking must not mint a second session.');

        $identity = $this->identities->findByProvider('google', 'sub-123');
        self::assertNotNull($identity);
        self::assertSame(99, $identity->accountId);
        self::assertSame('user@example.com', $identity->email);
        self::assertCount(1, $this->securityEvents->recorded);
        self::assertSame(SecurityEventType::OauthLinked, $this->securityEvents->recorded[0]['type']);
    }
}
