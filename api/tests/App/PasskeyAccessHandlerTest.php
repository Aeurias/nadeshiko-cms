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

final class PasskeyAccessHandlerTest extends PasskeyHandlerTestCase
{
    public function testManagementEndpointsRequireAuthentication(): void
    {
        $page = $this->app->handle($this->get('/profile/passkeys'));
        self::assertSame(401, $page->getStatusCode(), (string) $page->getBody());
        self::assertSame('authentication_required', $this->errorCode($page));

        $registrationOptions = $this->app->handle($this->postJson('/profile/passkeys/registration/options', [], ['_csrf' => 'x']));
        self::assertSame(401, $registrationOptions->getStatusCode());
        self::assertSame('authentication_required', $this->errorCode($registrationOptions));

        $registrationFinish = $this->app->handle($this->postJson('/profile/passkeys/registration/finish', [], ['id' => 'x']));
        self::assertSame(401, $registrationFinish->getStatusCode());
        self::assertSame('authentication_required', $this->errorCode($registrationFinish));

        $rename = $this->app->handle($this->postForm('/profile/passkeys/rename', [], ['credential_id' => '1', 'name' => 'Phone', '_csrf' => 'x']));
        self::assertSame(401, $rename->getStatusCode());
        self::assertSame('authentication_required', $this->errorCode($rename));

        $revoke = $this->app->handle($this->postForm('/profile/passkeys/revoke', [], ['credential_id' => '1', '_csrf' => 'x']));
        self::assertSame(401, $revoke->getStatusCode());
        self::assertSame('authentication_required', $this->errorCode($revoke));
    }

    public function testStepUpRequiredWhenSessionHasNoStepUpProof(): void
    {
        $created = $this->sessions->create(42, 'password');
        $cookies = $this->sessionCookies($created);

        $page = $this->app->handle($this->get('/profile/passkeys', $cookies));
        self::assertSame(403, $page->getStatusCode());
        self::assertSame('step_up_required', $this->errorCode($page));

        $options = $this->app->handle($this->postJson('/profile/passkeys/registration/options', $cookies, ['_csrf' => $created->rawCsrfToken]));
        self::assertSame(403, $options->getStatusCode());
        self::assertSame('step_up_required', $this->errorCode($options));

        $rename = $this->app->handle($this->postForm('/profile/passkeys/rename', $cookies, [
            'credential_id' => '1',
            'name' => 'Phone',
            '_csrf' => $created->rawCsrfToken,
        ]));
        self::assertSame(403, $rename->getStatusCode());
        self::assertSame('step_up_required', $this->errorCode($rename));

        $revoke = $this->app->handle($this->postForm('/profile/passkeys/revoke', $cookies, [
            'credential_id' => '1',
            '_csrf' => $created->rawCsrfToken,
        ]));
        self::assertSame(403, $revoke->getStatusCode());
        self::assertSame('step_up_required', $this->errorCode($revoke));
    }

    public function testStaleStepUpProofIsRejected(): void
    {
        $created = $this->staleStepUpSession(42);
        $cookies = $this->sessionCookies($created);

        $options = $this->app->handle($this->postJson('/profile/passkeys/registration/options', $cookies, ['_csrf' => $created->rawCsrfToken]));
        self::assertSame(403, $options->getStatusCode());
        self::assertSame('step_up_required', $this->errorCode($options));
        self::assertSame([], $this->challengesRepository->records, 'A stale step-up must not mint a challenge.');
    }

    public function testClaimRestrictedSessionIsRefusedForEveryManagementAction(): void
    {
        $created = $this->sessions->create(42, 'password', claimRestricted: true);
        $this->sessions->markStepUp($created->rawToken);
        $cookies = $this->sessionCookies($created);
        $credentialId = $this->credentialsRepository->create(42, "own\x00bytes", 'own-key', 0, [], 'Phone', $this->now);

        $page = $this->app->handle($this->get('/profile/passkeys', $cookies));
        self::assertSame(403, $page->getStatusCode());
        self::assertSame('claim_required', $this->errorCode($page));

        $options = $this->app->handle($this->postJson('/profile/passkeys/registration/options', $cookies, [
            '_csrf' => $created->rawCsrfToken,
        ]));
        self::assertSame(403, $options->getStatusCode());
        self::assertSame('claim_required', $this->errorCode($options));
        self::assertSame([], $this->challengesRepository->records, 'A restricted session must not mint a challenge.');

        $finish = $this->app->handle($this->postJson('/profile/passkeys/registration/finish', $cookies, [
            'id' => 'garbage',
            '_csrf' => $created->rawCsrfToken,
        ]));
        self::assertSame(403, $finish->getStatusCode());
        self::assertSame('claim_required', $this->errorCode($finish));

        $rename = $this->app->handle($this->postForm('/profile/passkeys/rename', $cookies, [
            'credential_id' => (string) $credentialId,
            'name' => 'Taken over',
            '_csrf' => $created->rawCsrfToken,
        ]));
        self::assertSame(403, $rename->getStatusCode());
        self::assertSame('claim_required', $this->errorCode($rename));
        self::assertSame('Phone', $this->credentialsRepository->listForAccount(42)[0]->name);

        $revoke = $this->app->handle($this->postForm('/profile/passkeys/revoke', $cookies, [
            'credential_id' => (string) $credentialId,
            '_csrf' => $created->rawCsrfToken,
        ]));
        self::assertSame(403, $revoke->getStatusCode());
        self::assertSame('claim_required', $this->errorCode($revoke));
        self::assertCount(1, $this->credentialsRepository->listForAccount(42));
    }
}
