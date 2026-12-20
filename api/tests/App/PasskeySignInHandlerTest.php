<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\App\Http\AuthPageRenderer;
use App\App\Http\FailClosedTurnstileVerifier;
use App\App\Http\HttpSupport;
use App\App\Http\PasskeyHandler;
use App\App\Http\PasskeySecurityEvents;
use App\App\Http\PasskeySignIn;
use App\Auth\AccountRepositoryInterface;
use App\Auth\GameAccountRecord;
use App\Auth\Passkey\PasskeyService;
use App\Auth\SecurityEventRecord;
use App\Auth\SecurityEventRepositoryInterface;
use App\Auth\SecurityEventType;
use App\Auth\TokenService;
use App\Auth\WebsiteBanRecord;
use App\Auth\WebsiteBanRepositoryInterface;
use App\RateLimit\InMemoryRateLimiter;
use App\RateLimit\ProgressiveDelayPolicy;
use App\RateLimit\RateLimitScope;
use App\Session\CreatedSession;
use App\Session\CsrfService;
use App\Session\SessionService;
use App\Tests\Auth\InMemorySessionRepository;
use App\Tests\Auth\Passkey\FakePasskeyChallengeRepository;
use App\Tests\Auth\Passkey\FakePasskeyCredentialRepository;
use Closure;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Slim\App;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;
use App\Tests\App\Support\PasskeyHandlerTestCase;
use App\Tests\App\Support\PasskeyHandlerFakeAccountRepository;
use App\Tests\App\Support\PasskeyHandlerFakeSecurityEventRepository;
use App\Tests\App\Support\PasskeyHandlerFakeWebsiteBans;

final class PasskeySignInHandlerTest extends PasskeyHandlerTestCase
{
    public function testBannedAccountCannotCompletePasskeySignIn(): void
    {
        $existing = $this->sessions->create(42, 'password');
        $bans = new PasskeyHandlerFakeWebsiteBans(true);
        $signIn = $this->makePasskeySignIn($bans);

        $response = $signIn->complete(
            42,
            $this->postJson('/auth/passkey/authentication/finish', [], []),
            (new ResponseFactory())->createResponse(),
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('passkey_verification_failed', $this->errorCode($response));
        self::assertSame(0, $this->sessionRepository->count(), 'A ban must end the account sessions and mint none.');
        self::assertNull($this->sessions->find($existing->rawToken));
        self::assertCount(1, $this->securityEvents->records);
        self::assertSame(SecurityEventType::LoginFailure, $this->securityEvents->records[0]->eventType);
        self::assertSame('passkey', $this->securityEvents->records[0]->authMethod);
        self::assertSame(1, $bans->checks);
    }

    public function testUnbannedAccountCompletesPasskeySignIn(): void
    {
        $signIn = $this->makePasskeySignIn(new PasskeyHandlerFakeWebsiteBans(false));

        $response = $signIn->complete(
            42,
            $this->postJson('/auth/passkey/authentication/finish', [], []),
            (new ResponseFactory())->createResponse(),
        );

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(1, $this->sessionRepository->count());
        self::assertSame('/profile', $this->jsonBody($response)['redirect'] ?? null);
    }
}
