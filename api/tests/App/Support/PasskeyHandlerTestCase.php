<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App\Support;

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
use App\Tests\Support\TemplatesDirectory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Slim\App;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;

require_once __DIR__ . '/HandlerFakes.php';

/**
 * PasskeyHandler over a real PasskeyService, real session and
 * CSRF services, and in-memory fake repositories, dispatched
 * through a Slim app with a real Twig view.
 *
 * UNVERIFIED: the finish-ceremony success paths (real
 * attestation and assertion against an authenticator) need a
 * browser virtual authenticator, so they are not faked here.
 * The finish tests cover the rejection path only: garbage
 * payloads fail with the one generic error and store nothing.
 */
abstract class PasskeyHandlerTestCase extends TestCase
{
    protected DateTimeImmutable $now;

    protected FakePasskeyCredentialRepository $credentialsRepository;

    protected FakePasskeyChallengeRepository $challengesRepository;

    protected InMemorySessionRepository $sessionRepository;

    protected SessionService $sessions;

    protected HttpSupport $http;

    protected PasskeyHandlerFakeAccountRepository $accounts;

    protected PasskeyHandlerFakeSecurityEventRepository $securityEvents;

    protected InMemoryRateLimiter $rateLimiter;

    protected CsrfService $csrf;

    /**
     * @var App<null>
     */
    protected App $app;

    protected function setUp(): void
    {
        $this->now = new DateTimeImmutable('2026-12-16T12:00:00+00:00');
        $clock = fn (): DateTimeImmutable => $this->now;

        $this->credentialsRepository = new FakePasskeyCredentialRepository();
        $this->challengesRepository = new FakePasskeyChallengeRepository();
        $passkeys = new PasskeyService(
            $this->credentialsRepository,
            $this->challengesRepository,
            $clock,
            'nadeshiko.cc',
            'Nadeshiko',
            'https://nadeshiko.cc',
        );

        $this->sessionRepository = new InMemorySessionRepository();
        $this->sessions = new SessionService(
            $this->sessionRepository,
            $clock,
            new TokenService($clock),
        );
        $this->csrf = new CsrfService(static fn (): string => 'test-app-key');
        $this->rateLimiter = new InMemoryRateLimiter(new ProgressiveDelayPolicy($clock));
        $this->http = new HttpSupport($this->csrf, $this->sessions, new FailClosedTurnstileVerifier(), $this->rateLimiter);
        $pages = new AuthPageRenderer($this->csrf);

        $this->accounts = new PasskeyHandlerFakeAccountRepository();
        $this->accounts->add(new GameAccountRecord(
            id: 42,
            username: 'PLAYERONE',
            salt: str_repeat("\x01", 32),
            verifier: str_repeat("\x02", 32),
        ));
        $this->accounts->add(new GameAccountRecord(
            id: 7,
            username: 'NEIGHBOUR',
            salt: str_repeat("\x03", 32),
            verifier: str_repeat("\x04", 32),
        ));

        $this->securityEvents = new PasskeyHandlerFakeSecurityEventRepository($clock);

        $handler = new PasskeyHandler(
            $this->sessions,
            $this->http,
            $pages,
            $passkeys,
            $this->credentialsRepository,
            $this->accounts,
            $this->securityEvents,
            null,
            $clock,
        );

        $view = Twig::create($this->templatesPath(), [
            'cache' => false,
            'autoescape' => 'html',
        ]);

        $this->app = new App(new ResponseFactory());
        $this->app->add(static function (ServerRequestInterface $request, RequestHandlerInterface $next) use ($view): ResponseInterface {
            return $next->handle($request->withAttribute('view', $view));
        });
        $this->app->get('/profile/passkeys', $handler->credentials(...));
        $this->app->post('/profile/passkeys/registration/options', $handler->registrationOptions(...));
        $this->app->post('/profile/passkeys/registration/finish', $handler->registrationFinish(...));
        $this->app->post('/auth/passkey/authentication/options', $handler->authenticationOptions(...));
        $this->app->post('/auth/passkey/authentication/finish', $handler->authenticationFinish(...));
        $this->app->post('/profile/passkeys/rename', $handler->rename(...));
        $this->app->post('/profile/passkeys/revoke', $handler->revoke(...));
    }

    protected function makePasskeySignIn(WebsiteBanRepositoryInterface $websiteBans): PasskeySignIn
    {
        return new PasskeySignIn(
            $this->sessions,
            $this->http,
            new PasskeySecurityEvents($this->securityEvents, $this->accounts),
            null,
            $websiteBans,
        );
    }

    protected function freshStepUpSession(int $accountId): CreatedSession
    {
        $created = $this->sessions->create($accountId, 'password');
        $this->sessions->markStepUp($created->rawToken);

        return $created;
    }

    protected function staleStepUpSession(int $accountId): CreatedSession
    {
        $originalNow = $this->now;
        $this->now = $originalNow->modify('-' . (PasskeyHandler::STEP_UP_MAX_AGE_SECONDS + 1) . ' seconds');

        try {
            $created = $this->sessions->create($accountId, 'password');
            $this->sessions->markStepUp($created->rawToken);
        } finally {
            $this->now = $originalNow;
        }

        return $created;
    }

    /**
     * @param array<string, string> $cookies
     */
    protected function get(string $path, array $cookies = []): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('GET', $path, [
            'REMOTE_ADDR' => '127.0.0.1',
        ])
            ->withCookieParams($cookies)
            ->withHeader('User-Agent', 'PasskeyHandlerTest/1.0');
    }

    /**
     * @param array<string, string> $cookies
     * @param array<string, mixed> $body
     */
    protected function postForm(string $path, array $cookies, array $body): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('POST', $path, [
            'REMOTE_ADDR' => '127.0.0.1',
        ])
            ->withCookieParams($cookies)
            ->withHeader('User-Agent', 'PasskeyHandlerTest/1.0')
            ->withParsedBody($body);
    }

    /**
     * @param array<string, string> $cookies
     * @param array<string, mixed> $payload
     */
    protected function postJson(string $path, array $cookies, array $payload): ServerRequestInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', $path, [
            'REMOTE_ADDR' => '127.0.0.1',
        ])
            ->withCookieParams($cookies)
            ->withHeader('User-Agent', 'PasskeyHandlerTest/1.0')
            ->withHeader('Content-Type', 'application/json');
        $request->getBody()->write(json_encode($payload, JSON_THROW_ON_ERROR));
        $request->getBody()->rewind();

        return $request;
    }

    /**
     * @return array<string, string>
     */
    protected function sessionCookies(CreatedSession $created): array
    {
        return [
            SessionService::COOKIE_NAME => $created->rawToken,
            CsrfService::SESSION_CSRF_COOKIE_NAME => $created->rawCsrfToken,
        ];
    }

    /**
     * @return array{cookies: array<string, string>, token: string}
     */
    protected function preAuthCsrf(): array
    {
        $token = $this->csrf->issuePreAuthToken();

        return [
            'cookies' => [CsrfService::COOKIE_NAME => $this->csrf->preAuthCookieValue($token)],
            'token' => $token,
        ];
    }

    protected function errorCode(ResponseInterface $response): ?string
    {
        $body = $this->jsonBody($response);
        $error = $body['error'] ?? null;

        return is_string($error) ? $error : null;
    }

    /**
     * @return array<string, mixed>
     */
    protected function jsonBody(ResponseInterface $response): array
    {
        $decoded = json_decode((string) $response->getBody(), true);

        return is_array($decoded) ? $decoded : [];
    }

    protected function base64UrlDecode(string $value): string
    {
        $base64 = strtr($value, '-_', '+/');
        $base64 .= str_repeat('=', (4 - (strlen($base64) % 4)) % 4);
        $decoded = base64_decode($base64, true);

        return $decoded === false ? '' : $decoded;
    }

    protected function templatesPath(): string
    {
        return TemplatesDirectory::path();
    }
}
