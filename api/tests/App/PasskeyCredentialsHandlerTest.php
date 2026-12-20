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

final class PasskeyCredentialsHandlerTest extends PasskeyHandlerTestCase
{
    public function testCredentialsPageListsOwnPasskeysWithCsrfAndHooks(): void
    {
        $created = $this->freshStepUpSession(42);
        $this->credentialsRepository->create(42, "own-credential\x00bytes", 'own-key', 3, ['internal'], 'Phone', $this->now);
        $this->credentialsRepository->create(42, "second-credential\x00bytes", 'second-key', 0, [], null, $this->now->modify('-1 day'));
        $this->credentialsRepository->create(7, "foreign-credential\x00bytes", 'foreign-key', 0, ['usb'], 'Neighbour key', $this->now);

        $response = $this->app->handle($this->get('/profile/passkeys', $this->sessionCookies($created)));
        $body = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode(), $body);
        self::assertStringContainsString('Phone', $body);
        self::assertStringContainsString('Unnamed passkey', $body);
        self::assertStringContainsString('2026-12-16 12:00:00 UTC', $body);
        self::assertStringContainsString('2026-12-15 12:00:00 UTC', $body);
        self::assertStringContainsString('Never used', $body);
        self::assertStringContainsString('internal', $body);
        self::assertStringContainsString('Not reported', $body);
        self::assertStringContainsString('id="passkey-register-button"', $body);
        self::assertStringContainsString('value="' . $created->rawCsrfToken . '"', $body);
        self::assertStringContainsString('/assets/js/passkey.js', $body);
        self::assertStringContainsString('Game login still uses your password.', $body);
        self::assertStringNotContainsString('Neighbour key', $body);
    }

    public function testCredentialsPageEscapesHostileName(): void
    {
        $created = $this->freshStepUpSession(42);
        $this->credentialsRepository->create(42, "hostile\x00bytes", 'hostile-key', 0, [], '<script>alert("xss")</script>', $this->now);

        $response = $this->app->handle($this->get('/profile/passkeys', $this->sessionCookies($created)));
        $body = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode(), $body);
        self::assertStringContainsString('&lt;script&gt;', $body);
        self::assertStringNotContainsString('<script>alert', $body);
    }

    public function testRenameOwnCredentialStoresName(): void
    {
        $created = $this->freshStepUpSession(42);
        $ownId = $this->credentialsRepository->create(42, "own\x00bytes", 'own-key', 0, [], null, $this->now);

        $response = $this->app->handle($this->postForm('/profile/passkeys/rename', $this->sessionCookies($created), [
            'credential_id' => (string) $ownId,
            'name' => 'Work laptop',
            '_csrf' => $created->rawCsrfToken,
        ]));

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('ok', $this->jsonBody($response)['status'] ?? null);
        self::assertSame('Work laptop', $this->credentialsRepository->listForAccount(42)[0]->name);
    }

    public function testRenameForeignCredentialAnswers404AndKeepsName(): void
    {
        $created = $this->freshStepUpSession(42);
        $foreignId = $this->credentialsRepository->create(7, "foreign\x00bytes", 'foreign-key', 0, [], 'Neighbour key', $this->now);

        $response = $this->app->handle($this->postForm('/profile/passkeys/rename', $this->sessionCookies($created), [
            'credential_id' => (string) $foreignId,
            'name' => 'Taken over',
            '_csrf' => $created->rawCsrfToken,
        ]));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('credential_not_found', $this->errorCode($response));
        self::assertSame('Neighbour key', $this->credentialsRepository->listForAccount(7)[0]->name);
    }

    public function testRenameWithWrongCsrfFails400AndKeepsName(): void
    {
        $created = $this->freshStepUpSession(42);
        $ownId = $this->credentialsRepository->create(42, "own\x00bytes", 'own-key', 0, [], 'Old name', $this->now);

        $response = $this->app->handle($this->postForm('/profile/passkeys/rename', $this->sessionCookies($created), [
            'credential_id' => (string) $ownId,
            'name' => 'New name',
            '_csrf' => 'wrong-token',
        ]));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('csrf_failed', $this->errorCode($response));
        self::assertSame('Old name', $this->credentialsRepository->listForAccount(42)[0]->name);
    }

    public function testRevokeForeignCredentialAnswers404(): void
    {
        $created = $this->freshStepUpSession(42);
        $foreignId = $this->credentialsRepository->create(7, "foreign\x00bytes", 'foreign-key', 0, [], 'Neighbour key', $this->now);

        $response = $this->app->handle($this->postForm('/profile/passkeys/revoke', $this->sessionCookies($created), [
            'credential_id' => (string) $foreignId,
            '_csrf' => $created->rawCsrfToken,
        ]));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('credential_not_found', $this->errorCode($response));
        self::assertCount(1, $this->credentialsRepository->listForAccount(7));
    }

    public function testRevokeOwnCredentialThenListIsEmpty(): void
    {
        $created = $this->freshStepUpSession(42);
        $ownId = $this->credentialsRepository->create(42, "own\x00bytes", 'own-key', 0, [], 'Phone', $this->now);

        $response = $this->app->handle($this->postForm('/profile/passkeys/revoke', $this->sessionCookies($created), [
            'credential_id' => (string) $ownId,
            '_csrf' => $created->rawCsrfToken,
        ]));

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame([], $this->credentialsRepository->listForAccount(42));

        $page = $this->app->handle($this->get('/profile/passkeys', $this->sessionCookies($created)));
        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString('You have no passkeys yet.', (string) $page->getBody());
    }
}
