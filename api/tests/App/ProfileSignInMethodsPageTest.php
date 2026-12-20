<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\App\Http\ProfileSignInMethodsHandler;
use App\Tests\Auth\OAuth\InMemoryOAuthIdentityRepository;

final class ProfileSignInMethodsPageTest extends ProfilePagesTestCase
{
    private InMemoryOAuthIdentityRepository $identities;

    private ProfileSignInMethodsHandler $handler;

    protected function setUp(): void
    {
        parent::setUp();

        $this->identities = new InMemoryOAuthIdentityRepository();
        $this->handler = new ProfileSignInMethodsHandler(
            $this->resolver,
            $this->identities,
            $this->pagesForSessions,
            static fn (): array => ['google', 'steam'],
        );
    }

    public function testNoSessionAnswers401(): void
    {
        $response = $this->handler->show($this->getRequest('/profile/sign-in-methods'), $this->response());

        self::assertSame(401, $response->getStatusCode());
    }

    public function testListsEachEnabledProviderUnlinked(): void
    {
        $created = $this->sessionService->create(155, 'password', false, '127.0.0.1', 'SignInMethods/1.0');

        $response = $this->handler->show(
            $this->getRequest('/profile/sign-in-methods', $this->sessionCookies($created)),
            $this->response(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('profile/sign-in-methods.twig', $this->lastTemplate);
        $providers = $this->lastPageData['providers'];
        self::assertCount(2, $providers);
        self::assertFalse($providers[0]['linked']);
        self::assertSame('/auth/oauth/google', $providers[0]['start_url']);
        self::assertSame('/auth/oauth/steam/start', $providers[1]['start_url']);
        self::assertFalse($this->lastPageData['step_up_fresh']);
    }

    public function testLinkedProviderShowsItsEmailAndFreshStepUpAllowsActions(): void
    {
        $created = $this->sessionService->create(155, 'password', false, '127.0.0.1', 'SignInMethods/1.0');
        $this->sessionService->markStepUp($created->rawToken);
        $this->identities->linkAccount('google', 'sub-1', 155, 'user@example.com');

        $this->handler->show(
            $this->getRequest('/profile/sign-in-methods', $this->sessionCookies($created)),
            $this->response(),
        );

        $providers = $this->lastPageData['providers'];
        self::assertTrue($this->lastPageData['step_up_fresh']);
        self::assertTrue($providers[0]['linked']);
        self::assertSame('Google', $providers[0]['name']);
        self::assertSame('user@example.com', $providers[0]['email']);
        self::assertNotSame('', $providers[0]['linked_at']);
        self::assertFalse($providers[1]['linked']);
    }

    public function testIdentityOfADisabledProviderStaysListedWithoutLinkAction(): void
    {
        $created = $this->sessionService->create(155, 'password', false, '127.0.0.1', 'SignInMethods/1.0');
        $this->sessionService->markStepUp($created->rawToken);
        $this->identities->linkAccount('discord', 'sub-9', 155, null);

        $this->handler->show(
            $this->getRequest('/profile/sign-in-methods', $this->sessionCookies($created)),
            $this->response(),
        );

        /** @var list<array<string, mixed>> $providers */
        $providers = $this->lastPageData['providers'];
        $discord = null;
        foreach ($providers as $provider) {
            if ($provider['key'] === 'discord') {
                $discord = $provider;
            }
        }

        self::assertNotNull($discord);
        self::assertTrue($discord['linked']);
        self::assertSame('Discord', $discord['name']);
        self::assertSame('', $discord['start_url']);
        self::assertNull($discord['email']);
    }

    public function testRefusedActionIsExplainedFromTheQueryString(): void
    {
        $created = $this->sessionService->create(155, 'password', false, '127.0.0.1', 'SignInMethods/1.0');

        $this->handler->show(
            $this->getRequest('/profile/sign-in-methods?error=step_up_required', $this->sessionCookies($created)),
            $this->response(),
        );

        self::assertStringContainsString('Confirm it is you', (string) $this->lastPageData['error']);
    }

    public function testUnknownErrorCodeShowsNoMessage(): void
    {
        $created = $this->sessionService->create(155, 'password', false, '127.0.0.1', 'SignInMethods/1.0');

        $this->handler->show(
            $this->getRequest('/profile/sign-in-methods?error=whatever', $this->sessionCookies($created)),
            $this->response(),
        );

        self::assertSame('', $this->lastPageData['error']);
    }

    public function testNoProvidersEnabledStillRendersThePage(): void
    {
        $handler = new ProfileSignInMethodsHandler($this->resolver, $this->identities, $this->pagesForSessions);
        $created = $this->sessionService->create(155, 'password', false, '127.0.0.1', 'SignInMethods/1.0');

        $response = $handler->show(
            $this->getRequest('/profile/sign-in-methods', $this->sessionCookies($created)),
            $this->response(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([], $this->lastPageData['providers']);
    }
}
