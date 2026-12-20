<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth\OAuth;

use App\Auth\SecurityEventType;
use Slim\Psr7\Factory\ServerRequestFactory;

final class OAuthUnlinkTest extends OAuthHandlerTestCase
{
    public function testUnlinkWithoutSessionAnswers401(): void
    {
        $this->buildScenario();

        $request = (new ServerRequestFactory())->createServerRequest('POST', '/profile/oauth/google/unlink')
            ->withParsedBody(['_csrf' => 'whatever']);
        $response = $this->app->handle($request);

        self::assertSame(401, $response->getStatusCode());
        self::assertStringContainsString('"error":"authentication_required"', (string) $response->getBody());
    }

    public function testUnlinkWithoutStepUpAnswers403AndKeepsIdentity(): void
    {
        $this->buildScenario();
        $this->identities->linkAccount('google', 'sub-123', 99, 'user@example.com');
        $created = $this->sessions->create(99, 'password', false, '127.0.0.1', 'OAuthHandlerTest/1.0');

        $response = $this->app->handle($this->unlinkRequest($created));

        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString('"error":"step_up_required"', (string) $response->getBody());
        self::assertNotNull($this->identities->findByProvider('google', 'sub-123'));
    }

    public function testUnlinkFromClaimRestrictedSessionAnswers403AndKeepsIdentity(): void
    {
        $this->buildScenario();
        $this->identities->linkAccount('google', 'sub-123', 99, 'user@example.com');
        $created = $this->sessions->create(99, 'password', false, '127.0.0.1', 'OAuthHandlerTest/1.0', claimRestricted: true);
        $this->sessions->markStepUp($created->rawToken);

        $response = $this->app->handle($this->unlinkRequest($created));

        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString('"error":"claim_required"', (string) $response->getBody());
        self::assertNotNull($this->identities->findByProvider('google', 'sub-123'));
        self::assertSame([], $this->securityEvents->recorded);
    }

    public function testUnlinkDeletesIdentityAndRecordsEvent(): void
    {
        $this->buildScenario();
        $this->identities->linkAccount('google', 'sub-123', 99, 'user@example.com');
        $created = $this->sessions->create(99, 'password', false, '127.0.0.1', 'OAuthHandlerTest/1.0');
        $this->sessions->markStepUp($created->rawToken);

        $response = $this->app->handle($this->unlinkRequest($created));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"status":"ok"', (string) $response->getBody());
        self::assertNull($this->identities->findByProvider('google', 'sub-123'));
        self::assertCount(1, $this->securityEvents->recorded);
        self::assertSame(SecurityEventType::OauthUnlinked, $this->securityEvents->recorded[0]['type']);
    }

    public function testUnlinkWithoutLinkedIdentityAnswers404(): void
    {
        $this->buildScenario();
        $created = $this->sessions->create(99, 'password', false, '127.0.0.1', 'OAuthHandlerTest/1.0');
        $this->sessions->markStepUp($created->rawToken);

        $response = $this->app->handle($this->unlinkRequest($created));

        self::assertSame(404, $response->getStatusCode());
        self::assertStringContainsString('"error":"oauth_not_linked"', (string) $response->getBody());
    }

    public function testUnlinkFromBannedAccountAnswers401AndDestroysSessions(): void
    {
        $this->buildScenario(new FakeOAuthWebsiteBans(true));
        $this->identities->linkAccount('google', 'sub-123', 99, 'user@example.com');
        $created = $this->sessions->create(99, 'password', false, '127.0.0.1', 'OAuthHandlerTest/1.0');
        $this->sessions->markStepUp($created->rawToken);

        $response = $this->app->handle($this->unlinkRequest($created));

        self::assertSame(401, $response->getStatusCode());
        self::assertStringContainsString('"error":"authentication_required"', (string) $response->getBody());
        self::assertNull($this->sessions->find($created->rawToken));
        self::assertNotNull($this->identities->findByProvider('google', 'sub-123'));
        self::assertSame([], $this->securityEvents->recorded);
    }

    public function testUnlinkFromUnbannedAccountStillSucceeds(): void
    {
        $this->buildScenario(new FakeOAuthWebsiteBans(false));
        $this->identities->linkAccount('google', 'sub-123', 99, 'user@example.com');
        $created = $this->sessions->create(99, 'password', false, '127.0.0.1', 'OAuthHandlerTest/1.0');
        $this->sessions->markStepUp($created->rawToken);

        $response = $this->app->handle($this->unlinkRequest($created));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"status":"ok"', (string) $response->getBody());
        self::assertNull($this->identities->findByProvider('google', 'sub-123'));
        self::assertNotNull($this->sessions->find($created->rawToken));
    }

    public function testUnlinkFromABrowserFormRedirectsBackOnSuccess(): void
    {
        $this->buildScenario();
        $this->identities->linkAccount('google', 'sub-123', 99, 'user@example.com');
        $created = $this->sessions->create(99, 'password', false, '127.0.0.1', 'OAuthHandlerTest/1.0');
        $this->sessions->markStepUp($created->rawToken);

        $response = $this->app->handle(
            $this->unlinkRequest($created)->withHeader('Accept', 'text/html,application/xhtml+xml'),
        );

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/profile/sign-in-methods', $response->getHeaderLine('Location'));
        self::assertNull($this->identities->findByProvider('google', 'sub-123'));
    }

    public function testUnlinkFromABrowserFormRedirectsBackWithTheRefusal(): void
    {
        $this->buildScenario();
        $this->identities->linkAccount('google', 'sub-123', 99, 'user@example.com');
        $created = $this->sessions->create(99, 'password', false, '127.0.0.1', 'OAuthHandlerTest/1.0');

        $response = $this->app->handle(
            $this->unlinkRequest($created)->withHeader('Accept', 'text/html'),
        );

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/profile/sign-in-methods?error=step_up_required', $response->getHeaderLine('Location'));
        self::assertNotNull($this->identities->findByProvider('google', 'sub-123'));
    }
}
