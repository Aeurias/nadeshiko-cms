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
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

final class LiveSessionCsrfTest extends TestCase
{
    public function testLiveSessionTokenIsReturnedForAValidSession(): void
    {
        $repository = new \App\Tests\Auth\InMemorySessionRepository();
        $clock = static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-12-16T12:00:00+00:00');
        $sessions = new SessionService($repository, $clock, new \App\Auth\TokenService($clock));
        $http = new \App\App\Http\HttpSupport(
            new CsrfService(static fn (): string => 'test-app-key'),
            $sessions,
            new \App\Tests\App\Support\FakeTurnstile(true),
        );

        $created = $sessions->create(42, 'password');
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/')
            ->withCookieParams([
                SessionService::COOKIE_NAME => $created->rawToken,
                CsrfService::SESSION_CSRF_COOKIE_NAME => $created->rawCsrfToken,
            ]);

        self::assertSame($created->rawCsrfToken, $http->liveSessionCsrfToken($request));
    }

    public function testNoTokenIsReturnedWithoutALiveSession(): void
    {
        $repository = new \App\Tests\Auth\InMemorySessionRepository();
        $clock = static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-12-16T12:00:00+00:00');
        $sessions = new SessionService($repository, $clock, new \App\Auth\TokenService($clock));
        $http = new \App\App\Http\HttpSupport(
            new CsrfService(static fn (): string => 'test-app-key'),
            $sessions,
            new \App\Tests\App\Support\FakeTurnstile(true),
        );

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/')
            ->withCookieParams([
                SessionService::COOKIE_NAME => 'stale-token',
                CsrfService::SESSION_CSRF_COOKIE_NAME => 'stale-csrf',
            ]);

        self::assertSame('', $http->liveSessionCsrfToken($request));
    }
}
