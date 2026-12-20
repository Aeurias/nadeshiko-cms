<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\Session\CsrfService;
use App\Session\SessionService;
use Slim\Views\Twig;

final class ProfileSessionsPageTest extends ProfilePagesTestCase
{
    public function testResolverTouchesSessionSoIdleExpirySlides(): void
    {
        $created = $this->sessionService->create(42, 'password');
        $originalIdleExpiresAt = $created->record->idleExpiresAt;

        $this->now = $this->now->modify('+' . (SessionService::IDLE_TIMEOUT_SECONDS - 60) . ' seconds');

        $resolved = $this->resolver->resolve($this->getRequest('/profile/sessions', $this->sessionCookies($created)));

        self::assertNotNull($resolved);
        self::assertSame(42, $resolved->accountId);

        $stored = $this->sessionService->find($created->rawToken);
        self::assertNotNull($stored);
        self::assertGreaterThan($originalIdleExpiresAt->getTimestamp(), $stored->idleExpiresAt->getTimestamp());
        self::assertSame($created->record->csrfTokenHash, $stored->csrfTokenHash);

        $this->now = $this->now->modify('+120 seconds');

        self::assertNotNull($this->sessionService->find($created->rawToken));
    }

    public function testUnauthenticatedRequestsGet401ForEveryProfilePage(): void
    {
        $landing = $this->sessionsHandler->index($this->getRequest('/profile'), $this->response());
        self::assertSame(401, $landing->getStatusCode());
        self::assertSame('application/json', $landing->getHeaderLine('Content-Type'));
        self::assertStringContainsString('"error":"authentication_required"', (string) $landing->getBody());

        $sessions = $this->sessionsHandler->show($this->getRequest('/profile/sessions'), $this->response());
        self::assertSame(401, $sessions->getStatusCode());
        self::assertSame('application/json', $sessions->getHeaderLine('Content-Type'));
        self::assertStringContainsString('"error":"authentication_required"', (string) $sessions->getBody());

        $characters = $this->charactersHandler->show($this->getRequest('/profile/characters'), $this->response());
        self::assertSame(401, $characters->getStatusCode());
        self::assertStringContainsString('"error":"authentication_required"', (string) $characters->getBody());

        $security = $this->securityHandler->show($this->getRequest('/profile/security-activity'), $this->response());
        self::assertSame(401, $security->getStatusCode());
        self::assertStringContainsString('"error":"authentication_required"', (string) $security->getBody());

        $revoke = $this->sessionsHandler->revoke(
            $this->postRequest('/profile/sessions/revoke', [], ['session_token_hash' => str_repeat('a', 64)]),
            $this->response(),
        );
        self::assertSame(401, $revoke->getStatusCode());
        self::assertStringContainsString('"error":"authentication_required"', (string) $revoke->getBody());
    }

    public function testProfileIndexRendersLandingPageForSignedInAccount(): void
    {
        $current = $this->sessionService->create(42, 'password');

        $response = $this->sessionsHandler->index(
            $this->getRequest('/profile', $this->sessionCookies($current)),
            $this->response(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('profile/index.twig', $this->lastTemplate);
    }

    public function testProfileIndexTemplateLinksEveryProfilePage(): void
    {
        $view = Twig::create($this->templatesPath(), [
            'cache' => false,
            'autoescape' => 'html',
        ]);
        $response = $view->render($this->response(), 'profile/index.twig', []);

        $body = (string) $response->getBody();
        foreach ([
            '/profile/sessions',
            '/profile/characters',
            '/profile/security-activity',
            '/profile/data-export',
            '/profile/email',
            '/profile/passkeys',
        ] as $href) {
            self::assertStringContainsString('href="' . $href . '"', $body);
        }

        // OAuth link and unlink events are listed on the security
        // activity page, so the landing page links it once.
        self::assertSame(1, substr_count($body, 'href="/profile/security-activity"'));
    }

    public function testSessionsShowMapsCurrentFlagAndCsrfCookie(): void
    {
        $current = $this->sessionService->create(42, 'password', ipAddress: '203.0.113.9', userAgent: 'CurrentBrowser/1.0');
        $other = $this->sessionService->create(42, 'password', ipAddress: '198.51.100.7', userAgent: 'OtherBrowser/2.0');
        $this->sessionService->create(7, 'password', userAgent: 'NeighbourBrowser/3.0');

        $cookies = $this->sessionCookies($current);
        $cookies[CsrfService::SESSION_CSRF_COOKIE_NAME] = 'raw-csrf-from-cookie';

        $response = $this->sessionsHandler->show(
            $this->getRequest('/profile/sessions', $cookies),
            $this->response(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('PAGE:profile/sessions.twig', (string) $response->getBody());
        self::assertSame('profile/sessions.twig', $this->lastTemplate);
        self::assertSame('raw-csrf-from-cookie', $this->lastPageData['csrf_token'] ?? null);

        $sessions = $this->lastPageData['sessions'] ?? null;
        self::assertIsArray($sessions);
        self::assertCount(2, $sessions);

        $currentMap = $this->mapForUserAgent($sessions, 'CurrentBrowser/1.0');
        self::assertTrue($currentMap['is_current'] ?? null);
        self::assertArrayNotHasKey('session_token_hash', $currentMap);
        self::assertSame('203.0.113.9', $currentMap['ip_address'] ?? null);
        self::assertSame('2026-12-16 12:00:00 UTC', $currentMap['created_at'] ?? null);
        self::assertSame('2026-12-16 12:00:00 UTC', $currentMap['last_seen_at'] ?? null);

        $otherMap = $this->mapForUserAgent($sessions, 'OtherBrowser/2.0');
        self::assertFalse($otherMap['is_current'] ?? null);
        self::assertSame($other->record->tokenHash, $otherMap['session_token_hash'] ?? null);
        self::assertSame('198.51.100.7', $otherMap['ip_address'] ?? null);
    }

    public function testSessionsTemplateCarriesCurrentPasswordOnRevokeForms(): void
    {
        $view = Twig::create($this->templatesPath(), [
            'cache' => false,
            'autoescape' => 'html',
        ]);
        $response = $view->render($this->response(), 'profile/sessions.twig', [
            'sessions' => [
                [
                    'user_agent' => 'OtherBrowser/2.0',
                    'ip_address' => '198.51.100.7',
                    'created_at' => '2026-12-16 12:00:00 UTC',
                    'last_seen_at' => '2026-12-16 12:00:00 UTC',
                    'is_current' => false,
                    'session_token_hash' => str_repeat('a', 64),
                ],
            ],
            'csrf_token' => 'csrf-value',
        ]);

        $body = (string) $response->getBody();
        self::assertSame(2, substr_count($body, 'name="current_password"'));
        self::assertStringContainsString('id="current_password_1"', $body);
        self::assertStringContainsString('id="revoke_others_password"', $body);
    }
}
