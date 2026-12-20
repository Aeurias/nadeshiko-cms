<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\App\Http\AuthPageRenderer;
use App\App\Http\SteamAuthHandler;
use App\Auth\OAuth\OAuthStateService;
use App\Auth\OAuth\SteamOpenIdProvider;
use App\Auth\WebsiteBanRepositoryInterface;
use App\Session\CsrfService;
use App\Session\SessionService;
use App\Tests\Auth\InMemorySessionRepository;
use Closure;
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

abstract class SteamAuthTestCase extends TestCase
{
    protected const string STEAM_ID = '76561198000000000';

    protected SteamInMemoryOAuthIdentityRepository $identities;

    protected InMemorySessionRepository $sessionRepository;

    protected SessionService $sessions;

    protected OAuthStateService $states;

    protected SteamFakeSecurityEventRepository $securityEvents;

    protected int $transportCalls = 0;

    /** @var array<string, string> */
    protected array $lastTransportFields = [];

    protected string $transportBody = "ns:http://specs.openid.net/auth/2.0\nis_valid:true\n";

    /** @var SlimApplication<ContainerInterface|null> */
    protected SlimApplication $app;

    protected function buildScenario(?WebsiteBanRepositoryInterface $websiteBans = null): void
    {
        $clock = $this->fixedClock();

        $this->identities = new SteamInMemoryOAuthIdentityRepository();
        $this->sessionRepository = new InMemorySessionRepository();
        $this->sessions = new SessionService($this->sessionRepository, $clock);
        $this->states = new OAuthStateService(static fn (): string => 'test-oauth-state-key', $clock);
        $this->securityEvents = new SteamFakeSecurityEventRepository();
        $this->transportCalls = 0;
        $this->lastTransportFields = [];
        $this->transportBody = "ns:http://specs.openid.net/auth/2.0\nis_valid:true\n";

        $csrf = new CsrfService(static fn (): string => 'test-app-key');
        $handler = new SteamAuthHandler(
            $this->makeSteamProvider(),
            $this->states,
            $this->identities,
            $this->sessions,
            new AuthPageRenderer($csrf),
            $this->securityEvents,
            clock: $clock,
            websiteBans: $websiteBans,
        );

        $this->app = $this->makeApp($handler);
    }

    /**
     * @return Closure(): DateTimeImmutable
     */
    protected function fixedClock(): Closure
    {
        return static fn (): DateTimeImmutable => new DateTimeImmutable('2026-12-16 12:00:00 UTC');
    }

    protected function makeSteamProvider(): SteamOpenIdProvider
    {
        return new SteamOpenIdProvider(
            'https://cms.example.test',
            'https://cms.example.test/auth/oauth/steam/callback',
            function (string $url, array $fields): string {
                $this->transportCalls++;
                $this->lastTransportFields = $fields;

                return $this->transportBody;
            },
        );
    }

    /**
     * @return SlimApplication<ContainerInterface|null>
     */
    protected function makeApp(SteamAuthHandler $handler): SlimApplication
    {
        $app = AppFactory::create(new ResponseFactory());

        $twigView = Twig::create($this->templatesPath(), [
            'cache' => false,
            'autoescape' => 'html',
        ]);
        $app->add(TwigMiddleware::create($app, $twigView));

        $app->get(
            '/auth/oauth/steam/start',
            static function (ServerRequestInterface $request, ResponseInterface $response) use ($handler): ResponseInterface {
                return $handler->start($request, $response);
            },
        );
        $app->get(
            '/auth/oauth/steam/callback',
            static function (ServerRequestInterface $request, ResponseInterface $response) use ($handler): ResponseInterface {
                return $handler->callback($request, $response);
            },
        );

        $app->addRoutingMiddleware();

        return $app;
    }

    protected function templatesPath(): string
    {
        return TemplatesDirectory::path();
    }

    protected function callbackRequestWithValidState(?string $sessionToken = null): ResponseInterface
    {
        $state = $this->states->issue();

        return $this->callbackRequest($state, $state, $sessionToken);
    }

    protected function callbackRequest(
        string $queryState,
        string $cookieState,
        ?string $sessionToken = null,
    ): ResponseInterface {
        $cookies = [SteamAuthHandler::STATE_COOKIE_NAME => $cookieState];
        if ($sessionToken !== null && $sessionToken !== '') {
            $cookies[SessionService::COOKIE_NAME] = $sessionToken;
        }

        $query = 'state=' . urlencode($queryState)
            . '&' . http_build_query($this->assertionParams($queryState));

        $request = (new ServerRequestFactory())->createServerRequest(
            'GET',
            '/auth/oauth/steam/callback?' . $query,
            ['REMOTE_ADDR' => '127.0.0.1'],
        )
            ->withCookieParams($cookies)
            ->withHeader('User-Agent', 'SteamAuthHandlerTest/1.0');

        return $this->app->handle($request);
    }

    /**
     * @return array<string, string>
     */
    protected function assertionParams(?string $returnToState = null): array
    {
        $claimedId = 'https://steamcommunity.com/openid/id/' . self::STEAM_ID;
        $returnTo = 'https://cms.example.test/auth/oauth/steam/callback'
            . ($returnToState === null ? '' : '?state=' . urlencode($returnToState));

        return [
            'openid.ns' => 'http://specs.openid.net/auth/2.0',
            'openid.mode' => 'id_res',
            'openid.op_endpoint' => 'https://steamcommunity.com/openid/login',
            'openid.claimed_id' => $claimedId,
            'openid.identity' => $claimedId,
            'openid.return_to' => $returnTo,
            'openid.response_nonce' => '2026-12-16T12:00:00Zfake-nonce',
            'openid.assoc_handle' => 'assoc-handle-1',
            'openid.signed' => 'op_endpoint,claimed_id,identity,return_to,response_nonce',
            'openid.sig' => 'fake-signature',
        ];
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
}
