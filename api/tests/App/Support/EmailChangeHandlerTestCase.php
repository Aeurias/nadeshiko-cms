<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App\Support;

use App\App\Http\AuthPageRenderer;
use App\App\Http\EmailChangeHandler;
use App\App\Http\HttpSupport;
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
 * Authenticated verified email change: step-up password proof, the
 * pending-email-first save, token issuance keyed by canonical
 * username, and mail addressed to the stored pending address. The
 * verified address must stay untouched until the verification link
 * is confirmed elsewhere.
 */
abstract class EmailChangeHandlerTestCase extends TestCase
{
    protected DateTimeImmutable $now;

    protected EmailChangeFakeAccountRepository $accounts;

    protected EmailChangeFakeCmsAccountRepository $cmsAccounts;

    protected EmailChangeFakeTokenRepository $tokenRepository;

    protected EmailChangeFakeMailer $mailer;

    protected SessionService $sessionService;

    protected TokenService $tokenService;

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

        $this->accounts = new EmailChangeFakeAccountRepository();
        $this->accounts->addAccount(42, 'PlayerOne', 'correct-horse');
        $this->cmsAccounts = new EmailChangeFakeCmsAccountRepository($this->now);
        $this->mailer = new EmailChangeFakeMailer();

        $clock = fn (): DateTimeImmutable => $this->now;
        $this->tokenService = new TokenService($clock);
        $this->sessionService = new SessionService(new InMemorySessionRepository(), $clock, $this->tokenService);
        $this->tokenRepository = new EmailChangeFakeTokenRepository($clock);
        $this->csrfService = new CsrfService(static fn (): string => 'test-app-key');

        $http = new HttpSupport($this->csrfService, $this->sessionService, new EmailChangeFakeTurnstile());

        $pageRenderer = function (string $template, array $data): string {
            $this->lastTemplate = $template;
            $this->lastPageData = $data;

            return 'PAGE:' . $template;
        };
        $pages = new AuthPageRenderer($this->csrfService, $pageRenderer);

        $handler = new EmailChangeHandler(
            $this->accounts,
            $this->sessionService,
            $http,
            $pages,
            new PasswordPolicy(),
            $this->cmsAccounts,
            $this->tokenService,
            $this->tokenRepository,
            $this->mailer,
            new EmailTokenLinkFactory('https://cms.example.com'),
            null,
        );

        $this->app = AppFactory::create(new ResponseFactory());
        $this->app->get('/profile/email', $handler->show(...));
        $this->app->post('/profile/email', $handler->change(...));
    }

    protected function seedVerifiedCmsAccount(int $accountId, string $email): void
    {
        $this->cmsAccounts->ensureForAccount($accountId, CmsAccountSource::Claim);
        self::assertTrue($this->cmsAccounts->promoteVerifiedEmail($accountId, $email, $this->now));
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
    ): ResponseInterface {
        if ($withPreAuthCsrf && !array_key_exists('_csrf', $body)) {
            $token = $this->csrfService->issuePreAuthToken();
            $body['_csrf'] = $token;
            if (!array_key_exists(CsrfService::COOKIE_NAME, $cookies)) {
                $cookies[CsrfService::COOKIE_NAME] = $this->csrfService->preAuthCookieValue($token);
            }
        }

        return $this->app->handle($this->postRequest($path, $cookies, $body));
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
