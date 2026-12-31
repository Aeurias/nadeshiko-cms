<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App\Support;

use App\App\Http\AuthPageRenderer;
use App\App\Http\HttpSupport;
use App\App\Http\PasswordChangeHandler;
use App\Auth\PasswordPolicy;
use App\Auth\TokenService;
use App\Auth\WebsiteBanRepositoryInterface;
use App\Session\CreatedSession;
use App\Session\CsrfService;
use App\Session\SessionService;
use App\Tests\Auth\InMemorySessionRepository;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App as SlimApplication;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

require_once __DIR__ . '/HandlerFakes.php';

/**
 * Authenticated password change: session gate, CSRF gate order,
 * current-password verification, policy and confirmation checks,
 * verifier rotation, other-session revocation, step-up marking
 * and security events.
 */
abstract class PasswordChangeHandlerTestCase extends TestCase
{
    protected const int ACCOUNT_ID = 42;

    protected const string USERNAME = 'Hero';

    protected const string CANONICAL_USERNAME = 'HERO';

    protected const string CURRENT_PASSWORD = 'old-secret-1';

    protected const string NEW_PASSWORD = 'new-secret-99';

    protected DateTimeImmutable $now;

    protected FakeAccountRepository $accounts;

    protected FakeSecurityEventRepository $securityEvents;

    protected InMemorySessionRepository $sessionRepository;

    protected SessionService $sessionService;

    protected CsrfService $csrfService;

    /** @var SlimApplication<ContainerInterface|null> */
    protected SlimApplication $app;

    protected string $lastTemplate = '';

    /** @var array<string, mixed> */
    protected array $lastPageData = [];

    protected function setUp(): void
    {
        $this->now = new DateTimeImmutable('2026-12-16T12:00:00+00:00');
        $this->lastTemplate = '';
        $this->lastPageData = [];

        $this->accounts = new FakeAccountRepository();
        $this->accounts->addAccount(self::ACCOUNT_ID, self::USERNAME, self::CURRENT_PASSWORD);
        $this->securityEvents = new FakeSecurityEventRepository();

        $clock = fn (): DateTimeImmutable => $this->now;
        $this->sessionRepository = new InMemorySessionRepository();
        $this->sessionService = new SessionService(
            $this->sessionRepository,
            $clock,
            new TokenService($clock),
        );
        $this->csrfService = new CsrfService(static fn (): string => 'test-app-key');

        $http = new HttpSupport($this->csrfService, $this->sessionService, new FakeTurnstile(true));

        $pageRenderer = function (string $template, array $data): string {
            $this->lastTemplate = $template;
            $this->lastPageData = $data;

            return 'PAGE:' . $template;
        };
        $pages = new AuthPageRenderer($this->csrfService, $pageRenderer);

        $handler = new PasswordChangeHandler(
            $this->accounts,
            $this->sessionService,
            $http,
            $pages,
            new PasswordPolicy(),
            $this->securityEvents,
        );

        $this->app = AppFactory::create(new ResponseFactory());
        $this->app->get(
            '/auth/password/change',
            static fn (ServerRequestInterface $request, ResponseInterface $response): ResponseInterface => $handler->show($request, $response),
        );
        $this->app->post(
            '/auth/password/change',
            static fn (ServerRequestInterface $request, ResponseInterface $response): ResponseInterface => $handler->change($request, $response),
        );
    }

    protected function handlerWithBans(WebsiteBanRepositoryInterface $websiteBans): PasswordChangeHandler
    {
        return new PasswordChangeHandler(
            $this->accounts,
            $this->sessionService,
            new HttpSupport($this->csrfService, $this->sessionService, new FakeTurnstile(true)),
            new AuthPageRenderer($this->csrfService),
            new PasswordPolicy(),
            $this->securityEvents,
            websiteBans: $websiteBans,
        );
    }

    /**
     * @param array<string, string> $fields
     */
    protected function changeRequest(CreatedSession $created, array $fields): ResponseInterface
    {
        $fields['_csrf'] = $created->rawCsrfToken;

        return $this->app->handle($this->postRequest(
            '/auth/password/change',
            $this->sessionCookies($created),
            $fields,
        ));
    }

    /**
     * @param array<string, string> $cookies
     */
    protected function getRequest(string $path, array $cookies = []): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('GET', $path, [
            'REMOTE_ADDR' => '127.0.0.1',
        ])
            ->withCookieParams($cookies);
    }

    /**
     * @param array<string, string> $cookies
     * @param array<string, mixed> $body
     */
    protected function postRequest(string $path, array $cookies, array $body): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('POST', $path, [
            'REMOTE_ADDR' => '127.0.0.1',
        ])
            ->withCookieParams($cookies)
            ->withParsedBody($body);
    }

    protected function cookieHeader(ResponseInterface $response, string $name): string
    {
        foreach ($response->getHeader('Set-Cookie') as $header) {
            if (str_starts_with($header, $name . '=')) {
                return $header;
            }
        }

        return '';
    }

    protected function httpDate(int $timestamp): string
    {
        return (new DateTimeImmutable('@' . $timestamp))->format('D, d M Y H:i:s') . ' GMT';
    }

    protected function cookieValue(ResponseInterface $response, string $name): string
    {
        $header = $this->cookieHeader($response, $name);
        if ($header === '') {
            return '';
        }

        $pair = explode(';', $header, 2)[0];

        return substr($pair, strlen($name) + 1);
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
}
