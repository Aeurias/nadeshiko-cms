<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth\OAuth;

use App\App\Http\AuthPageRenderer;
use App\App\Http\FailClosedTurnstileVerifier;
use App\App\Http\HttpSupport;
use App\App\Http\OAuthHandler;
use App\Auth\OAuth\OAuthStateService;
use App\Auth\WebsiteBanRepositoryInterface;
use App\RateLimit\RateLimiterInterface;
use App\Session\CreatedSession;
use App\Session\CsrfService;
use App\Session\SessionService;
use App\Tests\Auth\InMemorySessionRepository;
use DateTimeImmutable;
use App\Tests\Support\TemplatesDirectory;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App as SlimApplication;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;
use Slim\Views\TwigMiddleware;

abstract class OAuthHandlerTestCase extends TestCase
{
    protected FakeOAuthProvider $provider;
    protected InMemoryOAuthIdentityRepository $identities;
    protected InMemorySessionRepository $sessionRepository;
    protected SessionService $sessions;
    protected OAuthStateService $states;
    protected FakeSecurityEventRepository $securityEvents;

    /** @var SlimApplication<ContainerInterface|null> */
    protected SlimApplication $app;

    protected function buildScenario(
        ?WebsiteBanRepositoryInterface $websiteBans = null,
        ?RateLimiterInterface $rateLimiter = null,
    ): void {
        $clock = static fn (): DateTimeImmutable => new DateTimeImmutable('2026-12-16 12:00:00 UTC');

        $this->provider = new FakeOAuthProvider();
        $this->identities = new InMemoryOAuthIdentityRepository();
        $this->sessionRepository = new InMemorySessionRepository();
        $this->sessions = new SessionService($this->sessionRepository, $clock);
        $this->states = new OAuthStateService(static fn (): string => 'test-oauth-state-key', $clock);
        $this->securityEvents = new FakeSecurityEventRepository();

        $csrf = new CsrfService(static fn (): string => 'test-app-key');
        $handler = new OAuthHandler(
            ['google' => $this->provider],
            $this->states,
            $this->identities,
            new FakeAccountRepository(),
            $this->sessions,
            $csrf,
            new AuthPageRenderer($csrf),
            $this->securityEvents,
            http: new HttpSupport($csrf, $this->sessions, new FailClosedTurnstileVerifier()),
            clock: $clock,
            rateLimiter: $rateLimiter,
            websiteBans: $websiteBans,
        );

        $this->app = $this->makeApp($handler);
    }

    /**
     * @return SlimApplication<ContainerInterface|null>
     */
    protected function makeApp(OAuthHandler $handler): SlimApplication
    {
        $app = AppFactory::create(new ResponseFactory());

        $twigView = Twig::create($this->templatesPath(), [
            'cache' => false,
            'autoescape' => 'html',
        ]);
        $app->add(TwigMiddleware::create($app, $twigView));

        $app->get(
            '/auth/oauth/{provider}',
            static function (ServerRequestInterface $request, ResponseInterface $response, array $args) use ($handler): ResponseInterface {
                return $handler->start($args['provider'], $request, $response);
            },
        );
        $app->get(
            '/auth/oauth/{provider}/callback',
            static function (ServerRequestInterface $request, ResponseInterface $response, array $args) use ($handler): ResponseInterface {
                return $handler->callback($args['provider'], $request, $response);
            },
        );
        $app->post(
            '/profile/oauth/{provider}/unlink',
            static function (ServerRequestInterface $request, ResponseInterface $response, array $args) use ($handler): ResponseInterface {
                return $handler->unlink($args['provider'], $request, $response);
            },
        );
        $app->get(
            '/__test/login-with-oauth',
            static function (ServerRequestInterface $request, ResponseInterface $response) use ($twigView): ResponseInterface {
                return $twigView->render($response, 'auth/login.twig', [
                    'oauth_providers' => ['google'],
                    'csrf_token' => 'test-csrf-token',
                ]);
            },
        );
        $app->get(
            '/__test/login-without-oauth',
            static function (ServerRequestInterface $request, ResponseInterface $response) use ($twigView): ResponseInterface {
                return $twigView->render($response, 'auth/login.twig', [
                    'csrf_token' => 'test-csrf-token',
                ]);
            },
        );

        $app->addRoutingMiddleware();

        return $app;
    }

    protected function templatesPath(): string
    {
        return TemplatesDirectory::path();
    }

    protected function callbackRequestWithValidState(
        string $provider,
        string $code,
        ?string $sessionToken = null,
    ): ResponseInterface {
        $state = $this->states->issue();

        return $this->callbackRequest($provider, $state, $code, $state, $sessionToken);
    }

    protected function callbackRequest(
        string $provider,
        string $queryState,
        string $code,
        string $cookieState,
        ?string $sessionToken = null,
    ): ResponseInterface {
        $cookies = [OAuthHandler::STATE_COOKIE_NAME => $cookieState];
        if ($sessionToken !== null && $sessionToken !== '') {
            $cookies[SessionService::COOKIE_NAME] = $sessionToken;
        }

        $request = (new ServerRequestFactory())->createServerRequest(
            'GET',
            '/auth/oauth/' . $provider . '/callback?state=' . urlencode($queryState) . '&code=' . urlencode($code),
            ['REMOTE_ADDR' => '127.0.0.1'],
        )
            ->withCookieParams($cookies)
            ->withHeader('User-Agent', 'OAuthHandlerTest/1.0');

        return $this->app->handle($request);
    }

    protected function assertGenericFailure(ResponseInterface $response): void
    {
        self::assertSame(200, $response->getStatusCode());
        $body = (string) $response->getBody();
        self::assertStringContainsString('Sign-in not completed', $body);
        self::assertStringContainsString(
            'Sign-in was not completed. Please sign in with your password, or start again.',
            $body,
        );
        self::assertNull(
            $this->cookieValue($response, SessionService::COOKIE_NAME),
            'A failed callback must not set a session cookie.',
        );
    }

    protected function cookieValue(ResponseInterface $response, string $name): ?string
    {
        $header = $this->cookieHeaderLine($response, $name);
        if ($header === '') {
            return null;
        }

        $firstPart = explode(';', $header)[0];

        return substr($firstPart, strlen($name) + 1);
    }

    protected function cookieHeaderLine(ResponseInterface $response, string $name): string
    {
        foreach ($response->getHeader('Set-Cookie') as $header) {
            if (str_starts_with($header, $name . '=')) {
                return $header;
            }
        }

        return '';
    }

    protected function unlinkRequest(CreatedSession $created): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('POST', '/profile/oauth/google/unlink')
            ->withCookieParams([
                SessionService::COOKIE_NAME => $created->rawToken,
                CsrfService::SESSION_CSRF_COOKIE_NAME => $created->rawCsrfToken,
            ])
            ->withParsedBody(['_csrf' => $created->rawCsrfToken]);
    }
}
