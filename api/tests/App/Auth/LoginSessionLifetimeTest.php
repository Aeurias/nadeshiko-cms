<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App\Auth;

use App\Auth\SecurityEventType;
use App\Auth\WebsiteBanRecord;
use App\Auth\WebsiteBanRepositoryInterface;
use DateTimeImmutable;
use App\RateLimit\RateLimitScope;
use App\Session\CsrfService;
use App\Session\SessionService;
use App\Tests\App\Support\FakeRateLimiter;
use App\Tests\App\Support\FakeSecurityEventRepository;
use App\Tests\App\Support\HandlerTestCase;
use Slim\App as SlimApplication;
use App\Tests\App\Support\FakeWebsiteBans;

final class LoginSessionLifetimeTest extends HandlerTestCase
{
    public function testSessionCreatePassesIpAndUserAgentWithTruncationAndNullDefaults(): void
    {
        $app = $this->makeApp();

        $created = $this->sessionService->create(
            9,
            'password',
            ipAddress: '198.51.100.2',
            userAgent: str_repeat('U', 300),
        );
        self::assertSame('198.51.100.2', $created->record->ipAddress);
        self::assertSame(255, strlen($created->record->userAgent ?? ''));

        $legacy = $this->sessionService->create(9, 'password');
        self::assertNull($legacy->record->ipAddress);
        self::assertNull($legacy->record->userAgent);
    }

    public function testValidatedSessionPostSlidesIdleExpirySoSessionSurvives(): void
    {
        $app = $this->makeApp();
        $created = $this->sessionService->create(42, 'password');
        $originalIdleExpiresAt = $created->record->idleExpiresAt;

        $this->now = $this->now->modify('+' . (SessionService::IDLE_TIMEOUT_SECONDS - 60) . ' seconds');

        $response = $this->post(
            $app,
            '/auth/password/request-reset',
            [
                'username' => 'Ghost',
                'cf-turnstile-response' => 'widget-token',
                '_csrf' => $created->rawCsrfToken,
            ],
            [SessionService::COOKIE_NAME => $created->rawToken],
            false,
        );

        self::assertSame(200, $response->getStatusCode());
        $touched = $this->sessionService->find($created->rawToken);
        self::assertNotNull($touched);
        self::assertGreaterThan($originalIdleExpiresAt->getTimestamp(), $touched->idleExpiresAt->getTimestamp());
        self::assertSame($created->record->csrfTokenHash, $touched->csrfTokenHash);

        $this->now = $this->now->modify('+120 seconds');

        self::assertNotNull($this->sessionService->find($created->rawToken));
    }

    public function testValidatedSessionPostTouchIsCappedAtAbsoluteExpiry(): void
    {
        $app = $this->makeApp();
        $created = $this->sessionService->create(42, 'password');
        $targetTimestamp = $created->record->absoluteExpiresAt->getTimestamp() - 10;

        while ($this->now->getTimestamp() + SessionService::IDLE_TIMEOUT_SECONDS - 60 < $targetTimestamp) {
            $this->now = $this->now->modify('+' . (SessionService::IDLE_TIMEOUT_SECONDS - 60) . ' seconds');
            self::assertNotNull($this->sessionService->touch($created->rawToken));
        }

        $remaining = $targetTimestamp - $this->now->getTimestamp();
        self::assertGreaterThan(0, $remaining);
        $this->now = $this->now->modify('+' . $remaining . ' seconds');

        $before = $this->sessionService->find($created->rawToken);
        self::assertNotNull($before);
        self::assertLessThanOrEqual(
            $created->record->absoluteExpiresAt->getTimestamp(),
            $before->idleExpiresAt->getTimestamp(),
        );

        $response = $this->post(
            $app,
            '/auth/password/request-reset',
            [
                'username' => 'Ghost',
                'cf-turnstile-response' => 'widget-token',
                '_csrf' => $created->rawCsrfToken,
            ],
            [SessionService::COOKIE_NAME => $created->rawToken],
            false,
        );

        self::assertSame(200, $response->getStatusCode());
        $touched = $this->sessionService->find($created->rawToken);
        self::assertNotNull($touched);
        self::assertSame(
            $created->record->absoluteExpiresAt->getTimestamp(),
            $touched->idleExpiresAt->getTimestamp(),
        );
        self::assertSame($created->record->csrfTokenHash, $touched->csrfTokenHash);

        $this->now = $this->now->modify('+3600 seconds');

        self::assertNull($this->sessionService->find($created->rawToken));
        self::assertSame(0, $this->sessionRepository->count());
    }
}
