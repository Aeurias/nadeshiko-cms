<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App\Support;

use App\Announcements\AnnouncementRecord;
use App\Announcements\AnnouncementRepositoryInterface;
use App\Announcements\AnnouncementType;
use App\App\Http\AnnouncementsHandler;
use App\App\Http\AuthPageRenderer;
use App\App\Http\FailClosedTurnstileVerifier;
use App\App\Http\HttpSupport;
use App\App\Http\ProfileSessionResolver;
use App\Auth\AdminAccountRepositoryInterface;
use App\Auth\TokenService;
use App\Session\CreatedSession;
use App\Session\CsrfService;
use App\Session\SessionService;
use App\Tests\Auth\InMemorySessionRepository;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use App\Tests\Support\TemplatesDirectory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;

require_once __DIR__ . '/HandlerFakes.php';

abstract class AnnouncementsHandlerTestCase extends TestCase
{
    protected const int ADMIN_ACCOUNT_ID = 7;

    protected const int PLAYER_ACCOUNT_ID = 42;

    protected DateTimeImmutable $now;

    protected AnnouncementsFakeRepository $announcements;

    protected AnnouncementsFakeAdmins $admins;

    protected SessionService $sessionService;

    protected CsrfService $csrfService;

    protected HttpSupport $http;

    protected ProfileSessionResolver $resolver;

    protected AuthPageRenderer $pages;

    protected AnnouncementsHandler $handler;

    protected FakeAccountRepository $accounts;

    protected string $lastTemplate = '';

    /**
     * @var array<string, mixed>
     */
    protected array $lastPageData = [];

    protected function setUp(): void
    {
        $this->now = new DateTimeImmutable('2026-12-16T12:00:00+00:00');
        $this->lastTemplate = '';
        $this->lastPageData = [];
        $this->announcements = new AnnouncementsFakeRepository();
        $this->admins = new AnnouncementsFakeAdmins();
        $this->admins->grant(self::ADMIN_ACCOUNT_ID, null, $this->now);

        $clock = fn (): DateTimeImmutable => $this->now;
        $this->sessionService = new SessionService(
            new InMemorySessionRepository(),
            $clock,
            new TokenService($clock),
        );
        $this->csrfService = new CsrfService(static fn (): string => 'test-app-key');
        $this->http = new HttpSupport(
            $this->csrfService,
            $this->sessionService,
            new FailClosedTurnstileVerifier(),
        );
        $this->resolver = new ProfileSessionResolver($this->sessionService, $this->http);

        $pageRenderer = function (string $template, array $data): string {
            $this->lastTemplate = $template;
            $this->lastPageData = $data;

            return 'PAGE:' . $template;
        };
        $this->pages = new AuthPageRenderer($this->csrfService, $pageRenderer);

        $this->accounts = new FakeAccountRepository();
        $this->accounts->addAccount(self::ADMIN_ACCOUNT_ID, 'cmsadmin', 'FixturePass1');

        $this->handler = new AnnouncementsHandler(
            $this->resolver,
            $this->admins,
            $this->announcements,
            $this->http,
            $this->pages,
            $this->accounts,
        );
    }

    protected function seed(
        string $slug,
        string $title = 'Realm news',
        string $body = 'Something happened in the realm.',
        ?DateTimeImmutable $publishedAt = null,
        AnnouncementType $type = AnnouncementType::Announcement,
    ): AnnouncementRecord {
        return $this->announcements->seed($slug, $title, $body, $publishedAt, $type);
    }

    protected function realNow(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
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
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    protected function signedInBody(CreatedSession $created, array $values): array
    {
        return ['_csrf' => $created->rawCsrfToken, ...$values];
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

    protected function templatesPath(): string
    {
        return TemplatesDirectory::path();
    }
}
