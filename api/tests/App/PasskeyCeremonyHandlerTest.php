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

final class PasskeyCeremonyHandlerTest extends PasskeyHandlerTestCase
{
    public function testRegistrationOptionsShapeCarriesRpAndUser(): void
    {
        $created = $this->freshStepUpSession(42);

        $response = $this->app->handle($this->postJson('/profile/passkeys/registration/options', $this->sessionCookies($created), [
            '_csrf' => $created->rawCsrfToken,
        ]));
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        $payload = $this->jsonBody($response);
        self::assertIsArray($payload['rp'] ?? null);
        self::assertSame('nadeshiko.cc', $payload['rp']['id'] ?? null);
        self::assertSame('nadeshiko.cc', $payload['rp']['name'] ?? null);
        self::assertIsArray($payload['user'] ?? null);
        self::assertSame('PLAYERONE', $payload['user']['name'] ?? null);
        self::assertSame('PLAYERONE', $payload['user']['displayName'] ?? null);
        self::assertSame(pack('J', 42), $this->base64UrlDecode((string) ($payload['user']['id'] ?? '')));
        self::assertSame(PasskeyService::CHALLENGE_BYTES, strlen($this->base64UrlDecode((string) ($payload['challenge'] ?? ''))));
        self::assertSame([], $payload['excludeCredentials'] ?? null);

        $algorithms = [];
        foreach (($payload['pubKeyCredParams'] ?? []) as $parameter) {
            self::assertIsArray($parameter);
            $algorithms[] = $parameter['alg'] ?? null;
        }
        self::assertSame([-7, -257], $algorithms);

        self::assertCount(1, $this->challengesRepository->records);
        self::assertSame(42, $this->challengesRepository->records[0]->accountId);
        self::assertSame(PasskeyService::PURPOSE_REGISTRATION, $this->challengesRepository->records[0]->purpose);
    }

    public function testAuthenticationOptionsNeedNoSession(): void
    {
        $csrf = $this->preAuthCsrf();
        $response = $this->app->handle($this->postJson(
            '/auth/passkey/authentication/options',
            $csrf['cookies'],
            ['_csrf' => $csrf['token']],
        ));

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        $payload = $this->jsonBody($response);
        self::assertSame('nadeshiko.cc', $payload['rpId'] ?? null);
        self::assertSame([], $payload['allowCredentials'] ?? null);
        self::assertSame(PasskeyService::CHALLENGE_BYTES, strlen($this->base64UrlDecode((string) ($payload['challenge'] ?? ''))));

        self::assertCount(1, $this->challengesRepository->records);
        self::assertNull($this->challengesRepository->records[0]->accountId);
        self::assertSame(PasskeyService::PURPOSE_AUTHENTICATION, $this->challengesRepository->records[0]->purpose);
    }

    public function testBlockedAuthenticationOptionsAnswers429AndMintsNoChallenge(): void
    {
        $scope = RateLimitScope::PasskeyAuth->value;
        $identifier = HttpSupport::rateLimitIpIdentifier('127.0.0.1');
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->rateLimiter->recordFailure($scope, $identifier);
        }

        $csrf = $this->preAuthCsrf();
        $response = $this->app->handle($this->postJson(
            '/auth/passkey/authentication/options',
            $csrf['cookies'],
            ['_csrf' => $csrf['token']],
        ));

        self::assertSame(429, $response->getStatusCode());
        self::assertSame('rate_limited', $this->errorCode($response));
        self::assertSame(2, $this->jsonBody($response)['retry_after'] ?? null);
        self::assertSame([], $this->challengesRepository->records, 'A blocked options call must not mint a challenge.');
    }

    public function testRegistrationFinishGarbageFailsWithGenericError(): void
    {
        $created = $this->freshStepUpSession(42);

        $response = $this->app->handle($this->postJson('/profile/passkeys/registration/finish', $this->sessionCookies($created), [
            'id' => 'garbage',
            'rawId' => 'garbage',
            'type' => 'public-key',
            'response' => [],
            '_csrf' => $created->rawCsrfToken,
        ]));

        self::assertSame(400, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('passkey_verification_failed', $this->errorCode($response));
        self::assertSame([], $this->credentialsRepository->listForAccount(42));
        self::assertSame([], $this->securityEvents->records, 'A rejected registration must not record a success event.');
    }

    public function testRegistrationFinishWithoutCsrfFailsBeforeCeremony(): void
    {
        $created = $this->freshStepUpSession(42);

        $response = $this->app->handle($this->postJson('/profile/passkeys/registration/finish', $this->sessionCookies($created), [
            'id' => 'garbage',
        ]));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('csrf_failed', $this->errorCode($response));
    }

    public function testAuthenticationFinishGarbageFailsWithGenericError(): void
    {
        $csrf = $this->preAuthCsrf();
        $response = $this->app->handle($this->postJson(
            '/auth/passkey/authentication/finish',
            $csrf['cookies'],
            ['id' => 'x', '_csrf' => $csrf['token']],
        ));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('passkey_verification_failed', $this->errorCode($response));
        self::assertCount(1, $this->securityEvents->records);
        self::assertSame(SecurityEventType::LoginFailure, $this->securityEvents->records[0]->eventType);
        self::assertSame('passkey', $this->securityEvents->records[0]->authMethod);
        self::assertNull($this->securityEvents->records[0]->accountId);
    }

    public function testAuthenticationFinishGarbageStillAnswersGenericallyWhenEventStorageFails(): void
    {
        $this->securityEvents->fail = true;

        $csrf = $this->preAuthCsrf();
        $response = $this->app->handle($this->postJson(
            '/auth/passkey/authentication/finish',
            $csrf['cookies'],
            ['id' => 'x', '_csrf' => $csrf['token']],
        ));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('passkey_verification_failed', $this->errorCode($response));
    }

    public function testAuthenticationOptionsWithoutCsrfDoesNotMintChallenge(): void
    {
        $response = $this->app->handle($this->postJson('/auth/passkey/authentication/options', [], []));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('csrf_failed', $this->errorCode($response));
        self::assertSame([], $this->challengesRepository->records);
    }
}
