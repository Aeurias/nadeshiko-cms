<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\App\Http\FailClosedTurnstileVerifier;
use App\App\Http\HttpSupport;
use App\App\Http\PasskeyManagementGate;
use App\Auth\TokenService;
use App\Auth\WebsiteBanRepositoryInterface;
use App\Session\CreatedSession;
use App\Session\CsrfService;
use App\Session\SessionRecord;
use App\Session\SessionService;
use App\Tests\App\Support\PasskeyHandlerFakeWebsiteBans;
use App\Tests\Auth\InMemorySessionRepository;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

final class PasskeyManagementGateTest extends TestCase
{
    private DateTimeImmutable $now;

    private InMemorySessionRepository $sessionRepository;

    private SessionService $sessions;

    private HttpSupport $http;

    protected function setUp(): void
    {
        $this->now = new DateTimeImmutable('2026-12-16T12:00:00+00:00');
        $clock = fn (): DateTimeImmutable => $this->now;
        $this->sessionRepository = new InMemorySessionRepository($clock);
        $this->sessions = new SessionService($this->sessionRepository, $clock, new TokenService($clock));
        $this->http = new HttpSupport(
            new CsrfService(static fn (): string => 'test-app-key'),
            $this->sessions,
            new FailClosedTurnstileVerifier(),
        );
    }

    public function testBannedAccountIsRefusedAndItsSessionsAreDestroyed(): void
    {
        $created = $this->sessions->create(42, 'password');
        $this->sessions->markStepUp($created->rawToken);

        $result = $this->gate(new PasskeyHandlerFakeWebsiteBans(true))->requireSession(
            $this->requestWithSession($created),
            (new ResponseFactory())->createResponse(),
        );

        self::assertInstanceOf(ResponseInterface::class, $result);
        self::assertSame(401, $result->getStatusCode());
        self::assertSame('{"error":"authentication_required"}', (string) $result->getBody());
        self::assertNull($this->sessions->find($created->rawToken));
    }

    public function testUnbannedAccountStillPassesTheSessionGate(): void
    {
        $created = $this->sessions->create(42, 'password');
        $this->sessions->markStepUp($created->rawToken);

        $result = $this->gate(new PasskeyHandlerFakeWebsiteBans(false))->requireSession(
            $this->requestWithSession($created),
            (new ResponseFactory())->createResponse(),
        );

        self::assertInstanceOf(SessionRecord::class, $result);
        self::assertSame(42, $result->accountId);
        self::assertNotNull($this->sessions->find($created->rawToken));
    }

    public function testFutureStepUpTimestampIsRejected(): void
    {
        $created = $this->sessions->create(42, 'password');
        $this->sessions->markStepUp($created->rawToken);
        $this->now = $this->now->modify('-60 seconds');

        $result = $this->gate()->requireSession(
            $this->requestWithSession($created),
            (new ResponseFactory())->createResponse(),
        );

        self::assertInstanceOf(ResponseInterface::class, $result);
        self::assertSame(403, $result->getStatusCode());
        self::assertSame('{"error":"step_up_required"}', (string) $result->getBody());
    }

    private function gate(?WebsiteBanRepositoryInterface $bans = null): PasskeyManagementGate
    {
        return new PasskeyManagementGate(
            $this->sessions,
            $this->http,
            fn (): DateTimeImmutable => $this->now,
            300,
            $bans,
        );
    }

    private function requestWithSession(CreatedSession $created): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('GET', '/profile/passkeys')
            ->withCookieParams([SessionService::COOKIE_NAME => $created->rawToken]);
    }
}
