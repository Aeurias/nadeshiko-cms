<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\App\Http\LoginSessionCookies;
use App\Session\CsrfService;
use App\Session\SessionService;
use App\Tests\Auth\InMemorySessionRepository;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ResponseFactory;

final class LoginSessionCookiesTest extends TestCase
{
    public function testSessionCsrfCookieExpiresWithTheSession(): void
    {
        $clock = static fn (): DateTimeImmutable => new DateTimeImmutable('2026-12-16T12:00:00+00:00');
        $sessions = new SessionService(new InMemorySessionRepository(), $clock);
        $created = $sessions->create(42, 'password');

        $response = (new LoginSessionCookies($sessions))->apply(
            (new ResponseFactory())->createResponse(),
            $created,
        );

        $expectedExpires = 'Expires='
            . (new DateTimeImmutable('@' . $created->record->absoluteExpiresAt->getTimestamp()))
                ->format('D, d M Y H:i:s')
            . ' GMT';

        $sessionCookie = $this->cookieHeader($response, SessionService::COOKIE_NAME);
        $csrfCookie = $this->cookieHeader($response, CsrfService::SESSION_CSRF_COOKIE_NAME);

        self::assertStringContainsString($expectedExpires, $sessionCookie);
        self::assertStringStartsWith(
            CsrfService::SESSION_CSRF_COOKIE_NAME . '=' . $created->rawCsrfToken . ';',
            $csrfCookie,
        );
        self::assertStringContainsString($expectedExpires, $csrfCookie);
        self::assertStringContainsString('Path=/; Secure; HttpOnly; SameSite=Lax', $csrfCookie);
    }

    private function cookieHeader(ResponseInterface $response, string $name): string
    {
        foreach ($response->getHeader('Set-Cookie') as $header) {
            if (str_starts_with($header, $name . '=')) {
                return $header;
            }
        }

        return '';
    }
}
