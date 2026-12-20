<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App\Support;

use App\App\Http\AdminOpsHandler;
use App\App\Http\HttpSupport;
use App\App\Http\ProfileSessionResolver;
use App\Auth\AdminAccountRepositoryInterface;
use App\Auth\TokenPurpose;
use App\Auth\TokenService;
use App\Auth\WebsiteBanRecord;
use App\Auth\WebsiteBanRepositoryInterface;
use App\Characters\CharacterRecord;
use App\Characters\CharacterRepositoryInterface;
use App\Mail\EmailTokenLinkFactory;
use App\RateLimit\InMemoryRateLimiter;
use App\RateLimit\RateLimiterInterface;
use App\Session\CreatedSession;
use App\Session\CsrfService;
use App\Session\SessionService;
use App\Tests\Auth\InMemorySessionRepository;
use App\Tool\CharacterDumpTool;
use App\Tool\SoapCommandExecutorInterface;
use App\Tool\SoapGateway;
use App\Tool\ToolAuditRecord;
use App\Tool\ToolAuditRepositoryInterface;
use App\Tool\ToolCommandException;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

require_once __DIR__ . '/HandlerFakes.php';

abstract class AdminOpsHandlerTestCase extends TestCase
{
    protected const int ADMIN_ID = 42;

    protected const int TARGET_ID = 7;

    protected DateTimeImmutable $now;

    protected FakeAccountRepository $accounts;

    protected InMemorySessionRepository $sessionRepository;

    protected SessionService $sessionService;

    protected TokenService $tokenService;

    protected FakeTokenRepository $tokenRepository;

    protected FakeMailer $mailer;

    protected ProfileSessionResolver $resolver;

    protected HttpSupport $http;

    protected AdminOpsFakeAdminRepository $admins;

    protected AdminOpsFakeBanRepository $bans;

    /**
     * @var array<string, string>
     */
    protected array $storedEmails = [];

    /**
     * @var null|Closure(string): ?string
     */
    protected ?Closure $storedEmailLookup = null;

    protected function setUp(): void
    {
        $nowString = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        $this->now = new DateTimeImmutable($nowString, new DateTimeZone('UTC'));

        $clock = fn (): DateTimeImmutable => $this->now;
        $this->sessionRepository = new InMemorySessionRepository();
        $this->tokenService = new TokenService($clock);
        $this->sessionService = new SessionService($this->sessionRepository, $clock, $this->tokenService);
        $csrfService = new CsrfService(static fn (): string => 'test-app-key');
        $this->http = new HttpSupport($csrfService, $this->sessionService, new FakeTurnstile(true));
        $this->resolver = new ProfileSessionResolver($this->sessionService, $this->http);

        $this->accounts = new FakeAccountRepository();
        $this->accounts->addAccount(self::ADMIN_ID, 'Admin', 'admin-pass-1');
        $this->accounts->addAccount(self::TARGET_ID, 'Player', 'player-pass-1');

        $this->admins = new AdminOpsFakeAdminRepository();
        $this->admins->grant(self::ADMIN_ID, null, $this->now);
        $this->bans = new AdminOpsFakeBanRepository();
        $this->tokenRepository = new FakeTokenRepository($clock);
        $this->mailer = new FakeMailer();

        $this->storedEmails = ['PLAYER' => 'stored@example.com'];
        $this->storedEmailLookup = fn (string $canonicalUsername): ?string => $this->storedEmails[$canonicalUsername] ?? null;
    }

    protected function makeHandler(
        ?RateLimiterInterface $rateLimiter = null,
        ?CharacterRepositoryInterface $characters = null,
        ?CharacterDumpTool $characterDump = null,
    ): AdminOpsHandler {
        return new AdminOpsHandler(
            $this->resolver,
            $this->admins,
            $this->bans,
            $this->accounts,
            $this->sessionService,
            $this->sessionRepository,
            $this->http,
            $this->tokenService,
            $this->tokenRepository,
            $this->mailer,
            new EmailTokenLinkFactory('https://example.com'),
            $rateLimiter,
            $characters,
            $characterDump,
            $this->storedEmailLookup,
        );
    }

    protected function dumpTool(
        AdminOpsFakeCharacterRepository $characters,
        AdminOpsFakeSoapExecutor $executor,
    ): CharacterDumpTool {
        $gateway = new SoapGateway(
            $executor,
            new AdminOpsFakeToolAuditRepository(),
            fn (): DateTimeImmutable => $this->now,
        );

        return new CharacterDumpTool($characters, $gateway);
    }

    protected function character(bool $online = false): CharacterRecord
    {
        return new CharacterRecord(
            guid: 11,
            accountId: self::TARGET_ID,
            name: 'Testname',
            level: 80,
            classId: 1,
            raceId: 1,
            gender: 0,
            guildId: null,
            online: $online,
            totalTimeSeconds: 3600,
        );
    }

    protected function adminSession(): CreatedSession
    {
        return $this->sessionService->create(self::ADMIN_ID, 'password');
    }

    protected function response(): ResponseInterface
    {
        return (new ResponseFactory())->createResponse();
    }

    /**
     * @param array<string, string> $cookies
     * @param array<string, mixed> $body
     */
    protected function postRequest(array $cookies, array $body): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('POST', '/admin/ops', [
                'REMOTE_ADDR' => '127.0.0.1',
            ])
            ->withCookieParams($cookies)
            ->withParsedBody($body);
    }

    /**
     * @param array<string, mixed> $body
     */
    protected function postAs(CreatedSession $session, array $body): ServerRequestInterface
    {
        if (!array_key_exists('_csrf', $body) && !array_key_exists('csrf_token', $body)) {
            $body['_csrf'] = $session->rawCsrfToken;
        }

        return $this->postRequest($this->sessionCookies($session), $body);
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
     * @return array<string, mixed>
     */
    protected function jsonBody(ResponseInterface $response): array
    {
        $decoded = json_decode((string) $response->getBody(), true);
        if (!is_array($decoded)) {
            self::fail('Expected a JSON array response body.');
        }

        return $decoded;
    }
}
