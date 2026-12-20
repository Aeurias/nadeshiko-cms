<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App\Support;

use App\App\Http\AuthHandlers;
use App\App\Wiring\AuthHandlerDependencies;
use App\App\Wiring\RouteHandlers;
use App\App\Http\AuthPageRenderer;
use App\App\Http\ClaimHandler;
use App\App\Http\HttpSupport;
use App\App\Http\LoginHandler;
use App\App\Http\ProfileSessionResolver;
use App\App\Http\RegisterHandler;
use App\App\Routes;
use App\Auth\AccountRepositoryInterface;
use App\Auth\CmsAccountRecord;
use App\Auth\CmsAccountRepositoryInterface;
use App\Auth\CmsAccountSource;
use App\Auth\GameAccountRecord;
use App\Auth\PasswordPolicy;
use App\Auth\Srp6Verifier;
use App\Auth\TokenPurpose;
use App\Auth\TokenRecord;
use App\Auth\TokenRepositoryInterface;
use App\Auth\TokenService;
use App\Auth\TurnstileVerificationResult;
use App\Auth\TurnstileVerifierInterface;
use App\Mail\EmailTokenLinkFactory;
use App\Mail\MailDeliveryException;
use App\Mail\MailerInterface;
use App\Mail\OutgoingEmail;
use App\Session\CreatedSession;
use App\Session\CsrfService;
use App\Session\SessionRecord;
use App\Session\SessionService;
use App\Tests\Auth\InMemorySessionRepository;
use Closure;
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
 * Pre-CMS claim flow: restricted sessions at login, the claim page
 * and submit, the resolver gate, and verified-email promotion.
 * Session fixtures use the claimRestricted contract parameter.
 */
abstract class ClaimHandlerTestCase extends TestCase
{
    protected DateTimeImmutable $now;

    protected ClaimFakeAccountRepository $accounts;

    protected ClaimFakeCmsAccountRepository $cmsAccounts;

    protected ClaimFakeTokenRepository $tokenRepository;

    protected ClaimFakeMailer $mailer;

    protected InMemorySessionRepository $sessionRepository;

    protected SessionService $sessionService;

    protected TokenService $tokenService;

    protected CsrfService $csrfService;

    protected LoginHandler $loginHandler;

    protected RegisterHandler $registerHandler;

    protected ProfileSessionResolver $resolver;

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

        $this->accounts = new ClaimFakeAccountRepository();
        $this->cmsAccounts = new ClaimFakeCmsAccountRepository($this->now);
        $this->mailer = new ClaimFakeMailer();

        $clock = fn (): DateTimeImmutable => $this->now;
        $this->tokenService = new TokenService($clock);
        $this->sessionRepository = new InMemorySessionRepository();
        $this->sessionService = new SessionService($this->sessionRepository, $clock, $this->tokenService);
        $this->tokenRepository = new ClaimFakeTokenRepository($clock);
        $this->csrfService = new CsrfService(static fn (): string => 'test-app-key');

        $turnstile = new ClaimFakeTurnstile();
        $http = new HttpSupport($this->csrfService, $this->sessionService, $turnstile);

        $pageRenderer = function (string $template, array $data): string {
            $this->lastTemplate = $template;
            $this->lastPageData = $data;

            return 'PAGE:' . $template;
        };
        $pages = new AuthPageRenderer($this->csrfService, $pageRenderer);
        $emailLinks = new EmailTokenLinkFactory('https://cms.example.com');
        $storedEmailLookup = static fn (string $username): ?string => null;
        $createAccount = fn (string $u, string $s, string $v): int => $this->accounts->createAccount($u, $s, $v);

        $this->loginHandler = new LoginHandler(
            $this->accounts,
            $this->sessionService,
            $http,
            $pages,
            null,
            $this->cmsAccounts,
        );
        $this->registerHandler = new RegisterHandler(
            $this->accounts,
            new PasswordPolicy(),
            $this->tokenService,
            $this->tokenRepository,
            $createAccount,
            $http,
            $pages,
            $this->mailer,
            $emailLinks,
            $storedEmailLookup,
            null,
            $this->cmsAccounts,
        );
        $this->resolver = new ProfileSessionResolver($this->sessionService, $http);

        $handlers = new AuthHandlers(
            $this->accounts,
            $this->sessionService,
            $turnstile,
            new PasswordPolicy(),
            $this->tokenService,
            new AuthHandlerDependencies(
                tokenRepository: $this->tokenRepository,
                createAccount: $createAccount,
                pageRenderer: $pageRenderer,
                csrfService: $this->csrfService,
                mailer: $this->mailer,
                emailLinks: $emailLinks,
                storedEmailLookup: $storedEmailLookup,
                cmsAccounts: $this->cmsAccounts,
            ),
        );
        $claimHandler = new ClaimHandler(
            $this->sessionService,
            $http,
            $pages,
            $this->cmsAccounts,
            $this->tokenService,
            $this->tokenRepository,
            $this->mailer,
            $emailLinks,
            $this->accounts,
        );

        $this->app = AppFactory::create(new ResponseFactory());
        Routes::register($this->app, $handlers, new RouteHandlers(claimHandler: $claimHandler));
    }

    protected function seedVerifiedCmsAccount(int $accountId, string $email): void
    {
        $this->cmsAccounts->ensureForAccount($accountId, CmsAccountSource::Claim);
        self::assertTrue($this->cmsAccounts->promoteVerifiedEmail($accountId, $email, $this->now));
    }

    protected function loginDirectly(string $username, string $password): ResponseInterface
    {
        $csrfToken = $this->csrfService->issuePreAuthToken();

        return $this->loginHandler->login(
            $this->postRequest('/auth/login', [
                CsrfService::COOKIE_NAME => $this->csrfService->preAuthCookieValue($csrfToken),
            ], [
                'username' => $username,
                'password' => $password,
                'cf-turnstile-response' => 'widget-token',
                '_csrf' => $csrfToken,
            ]),
            $this->response(),
        );
    }

    protected function sessionRecordFromLoginResponse(ResponseInterface $response): ?SessionRecord
    {
        self::assertSame(1, preg_match(
            '/__Host-wow-session=([^;]+);/',
            $response->getHeaderLine('Set-Cookie'),
            $matches,
        ));
        $rawToken = $matches[1];

        return $this->sessionService->find($rawToken);
    }

    protected function response(): ResponseInterface
    {
        return (new ResponseFactory())->createResponse();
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

    /**
     * @param array<string, string> $cookies
     */
    protected function get(string $path, array $cookies = []): ResponseInterface
    {
        return $this->app->handle($this->getRequest($path, $cookies));
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $cookies
     */
    protected function post(
        string $path,
        array $body = [],
        array $cookies = [],
        bool $withPreAuthCsrf = true,
        ?string $accept = null,
    ): ResponseInterface {
        if ($withPreAuthCsrf && !array_key_exists('_csrf', $body)) {
            $token = $this->csrfService->issuePreAuthToken();
            $body['_csrf'] = $token;
            if (!array_key_exists(CsrfService::COOKIE_NAME, $cookies)) {
                $cookies[CsrfService::COOKIE_NAME] = $this->csrfService->preAuthCookieValue($token);
            }
        }

        $request = $this->postRequest($path, $cookies, $body);
        if ($accept !== null) {
            $request = $request->withHeader('Accept', $accept);
        }

        return $this->app->handle($request);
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
