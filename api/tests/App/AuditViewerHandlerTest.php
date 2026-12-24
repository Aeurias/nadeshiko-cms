<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\App\Http\AuditViewerHandler;
use App\App\Http\AuthPageRenderer;
use App\App\Http\FailClosedTurnstileVerifier;
use App\App\Http\HttpSupport;
use App\App\Http\ProfileSessionResolver;
use App\Auth\AdminAccountRepositoryInterface;
use App\Auth\SecurityEventRecord;
use App\Auth\SecurityEventRepositoryInterface;
use App\Auth\SecurityEventType;
use App\Auth\TokenService;
use App\Session\CreatedSession;
use App\Session\CsrfService;
use App\Session\SessionService;
use App\Tests\Auth\InMemorySessionRepository;
use App\Tests\Tool\FakeAuditRepository;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;

final class AuditViewerHandlerTest extends TestCase
{
    private const int ADMIN_ACCOUNT_ID = 7;

    private const int PLAYER_ACCOUNT_ID = 42;

    private const int TARGET_ACCOUNT_ID = 99;

    private DateTimeImmutable $now;

    private AuditViewerFakeSecurityEvents $securityEvents;

    private FakeAuditRepository $toolAudit;

    private SessionService $sessionService;

    private AuditViewerHandler $handler;

    private string $lastTemplate = '';

    /**
     * @var array<string, mixed>
     */
    private array $lastPageData = [];

    protected function setUp(): void
    {
        $this->now = new DateTimeImmutable('2026-12-16T12:00:00+00:00');
        $this->lastTemplate = '';
        $this->lastPageData = [];

        $clock = fn (): DateTimeImmutable => $this->now;
        $this->sessionService = new SessionService(
            new InMemorySessionRepository(),
            $clock,
            new TokenService($clock),
        );
        $csrfService = new CsrfService(static fn (): string => 'test-app-key');
        $http = new HttpSupport(
            $csrfService,
            $this->sessionService,
            new FailClosedTurnstileVerifier(),
        );
        $resolver = new ProfileSessionResolver($this->sessionService, $http);

        $admins = new AuditViewerFakeAdmins();
        $admins->grant(self::ADMIN_ACCOUNT_ID, null, $this->now);

        $pageRenderer = function (string $template, array $data): string {
            $this->lastTemplate = $template;
            $this->lastPageData = $data;

            return 'PAGE:' . $template;
        };
        $pages = new AuthPageRenderer($csrfService, $pageRenderer);

        $this->securityEvents = new AuditViewerFakeSecurityEvents();
        $this->toolAudit = new FakeAuditRepository();
        $this->handler = new AuditViewerHandler(
            $resolver,
            $admins,
            $this->securityEvents,
            $this->toolAudit,
            $pages,
        );
    }

    public function testUnauthenticatedAndNonAdminAreGated(): void
    {
        $anonymous = $this->handler->show($this->getRequest([], []), $this->response());
        self::assertSame(401, $anonymous->getStatusCode());
        self::assertStringContainsString('"error":"authentication_required"', (string) $anonymous->getBody());

        $player = $this->sessionService->create(self::PLAYER_ACCOUNT_ID, 'password');
        $forbidden = $this->handler->show(
            $this->getRequest(['account_id' => '99'], $this->sessionCookies($player)),
            $this->response(),
        );
        self::assertSame(403, $forbidden->getStatusCode());
        self::assertStringContainsString('"error":"forbidden"', (string) $forbidden->getBody());
    }

    public function testInvalidAccountIdAnswers400(): void
    {
        $admin = $this->sessionService->create(self::ADMIN_ACCOUNT_ID, 'password');

        $queries = [
            ['account_id' => ''],
            ['account_id' => '0'],
            ['account_id' => '-1'],
            ['account_id' => 'abc'],
            ['account_id' => '9.9'],
        ];

        foreach ($queries as $query) {
            $response = $this->handler->show(
                $this->getRequest($query, $this->sessionCookies($admin)),
                $this->response(),
            );
            self::assertSame(400, $response->getStatusCode());
            self::assertStringContainsString('"error":"invalid_account"', (string) $response->getBody());
        }
    }

    public function testMissingAccountIdListsTheSignedInAdmin(): void
    {
        $admin = $this->sessionService->create(self::ADMIN_ACCOUNT_ID, 'password');

        $response = $this->handler->show(
            $this->getRequest([], $this->sessionCookies($admin)),
            $this->response(),
        );

        self::assertSame(200, $response->getStatusCode());
    }

    public function testMergedTimelineIsNewestFirstWithDisplayStrings(): void
    {
        $base = new DateTimeImmutable('2026-12-16T12:00:00+00:00');
        $this->securityEvents->records[] = $this->securityRecord(
            id: 1,
            type: SecurityEventType::LoginSuccess,
            createdAt: $base->modify('-3 days'),
        );
        $this->securityEvents->records[] = $this->securityRecord(
            id: 2,
            type: SecurityEventType::PasswordChanged,
            createdAt: $base->modify('-1 day'),
        );
        $this->toolAudit->record(
            actorAccountId: self::TARGET_ACCOUNT_ID,
            tool: 'character.unstuck',
            characterName: 'Hero',
            itemId: null,
            success: true,
            errorClass: null,
            createdAt: $base->modify('-2 days'),
        );
        $this->toolAudit->record(
            actorAccountId: self::TARGET_ACCOUNT_ID,
            tool: 'send.items',
            characterName: 'Hero',
            itemId: 1234,
            success: false,
            errorClass: 'RuntimeException',
            createdAt: $base->modify('-12 hours'),
        );

        $admin = $this->sessionService->create(self::ADMIN_ACCOUNT_ID, 'password');
        $response = $this->handler->show(
            $this->getRequest(['account_id' => (string) self::TARGET_ACCOUNT_ID], $this->sessionCookies($admin)),
            $this->response(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('admin/audit.twig', $this->lastTemplate);
        self::assertSame(self::TARGET_ACCOUNT_ID, $this->lastPageData['account_id'] ?? null);

        $timeline = $this->lastPageData['timeline'] ?? null;
        self::assertIsArray($timeline);
        self::assertSame(
            ['Sent items', 'Password changed', 'Unstuck a character', 'Signed in'],
            array_column($timeline, 'label'),
        );
        self::assertSame(['tool', 'security', 'tool', 'security'], array_column($timeline, 'kind'));
        self::assertStringContainsString('Failed', $timeline[0]['detail'] ?? '');
        self::assertStringContainsString('Item: 1234', $timeline[0]['detail'] ?? '');
        self::assertStringContainsString('Error: RuntimeException', $timeline[0]['detail'] ?? '');
        self::assertStringContainsString('Completed', $timeline[2]['detail'] ?? '');
        self::assertStringContainsString('Character: Hero', $timeline[2]['detail'] ?? '');
        self::assertStringContainsString('Method: password', $timeline[3]['detail'] ?? '');
        self::assertSame(
            $base->modify('-12 hours')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s') . ' UTC',
            $timeline[0]['created_at'] ?? null,
        );
    }

    public function testEverySecurityEventTypeHasALabel(): void
    {
        $base = new DateTimeImmutable('2026-12-16T12:00:00+00:00');
        $id = 0;
        foreach (SecurityEventType::cases() as $type) {
            $id++;
            $this->securityEvents->records[] = $this->securityRecord(
                id: $id,
                type: $type,
                createdAt: $base->modify('-' . $id . ' hours'),
            );
        }

        $admin = $this->sessionService->create(self::ADMIN_ACCOUNT_ID, 'password');
        $response = $this->handler->show(
            $this->getRequest(['account_id' => (string) self::TARGET_ACCOUNT_ID], $this->sessionCookies($admin)),
            $this->response(),
        );

        self::assertSame(200, $response->getStatusCode());
        $timeline = $this->lastPageData['timeline'] ?? null;
        self::assertIsArray($timeline);
        self::assertCount(count(SecurityEventType::cases()), $timeline);
        foreach (array_column($timeline, 'label') as $label) {
            self::assertIsString($label);
            self::assertNotSame('', $label);
        }
    }

    public function testTimelineIsEmptyForQuietAccount(): void
    {
        $admin = $this->sessionService->create(self::ADMIN_ACCOUNT_ID, 'password');

        $response = $this->handler->show(
            $this->getRequest(['account_id' => '12345'], $this->sessionCookies($admin)),
            $this->response(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([], $this->lastPageData['timeline'] ?? null);
    }

    public function testAuditTemplateRendersAndEscapesTimeline(): void
    {
        $view = Twig::create($this->templatesPath(), [
            'cache' => false,
            'autoescape' => 'html',
        ]);

        $body = (string) $view->render($this->response(), 'admin/audit.twig', [
            'account_id' => 99,
            'timeline' => [
                [
                    'kind' => 'tool',
                    'kind_label' => 'Tool run',
                    'label' => 'Sent items',
                    'created_at' => '2026-12-16 00:00:00 UTC',
                    'detail' => '<script>alert("xss")</script>',
                ],
            ],
        ])->getBody();

        self::assertStringContainsString('Audit log', $body);
        self::assertStringContainsString('cms-admin-page', $body);
        self::assertStringContainsString('cms-admin-card--audit', $body);
        self::assertStringContainsString('action="/admin/audit"', $body);
        self::assertStringContainsString('&lt;script&gt;', $body);
        self::assertStringNotContainsString('<script>alert', $body);
    }

    private function securityRecord(int $id, SecurityEventType $type, DateTimeImmutable $createdAt): SecurityEventRecord
    {
        return new SecurityEventRecord(
            id: $id,
            accountId: self::TARGET_ACCOUNT_ID,
            canonicalUsername: 'targetuser',
            eventType: $type,
            authMethod: 'password',
            ipAddress: '127.0.0.1',
            userAgent: 'TestBrowser',
            createdAt: $createdAt,
        );
    }

    private function response(): ResponseInterface
    {
        return (new ResponseFactory())->createResponse();
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string> $cookies
     */
    private function getRequest(array $query, array $cookies): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('GET', '/admin/audit', [
                'REMOTE_ADDR' => '127.0.0.1',
            ])
            ->withQueryParams($query)
            ->withCookieParams($cookies);
    }

    /**
     * @return array<string, string>
     */
    private function sessionCookies(CreatedSession $created): array
    {
        return [
            SessionService::COOKIE_NAME => $created->rawToken,
            CsrfService::SESSION_CSRF_COOKIE_NAME => $created->rawCsrfToken,
        ];
    }

    private function templatesPath(): string
    {
        $candidates = [
            dirname(__DIR__, 2) . '/templates',
            dirname(__DIR__, 3) . '/templates',
            '/app/templates',
        ];

        foreach ($candidates as $candidate) {
            if (is_file($candidate . '/admin/audit.twig')) {
                return $candidate;
            }
        }

        return $candidates[1];
    }
}

/**
 * In-memory security events for the audit viewer tests.
 */
final class AuditViewerFakeSecurityEvents implements SecurityEventRepositoryInterface
{
    /**
     * @var list<SecurityEventRecord>
     */
    public array $records = [];

    private int $nextId = 1;

    public function record(
        ?int $accountId,
        ?string $canonicalUsername,
        SecurityEventType $type,
        ?string $authMethod,
        ?string $ipAddress,
        ?string $userAgent,
    ): int {
        $record = new SecurityEventRecord(
            id: $this->nextId,
            accountId: $accountId,
            canonicalUsername: $canonicalUsername,
            eventType: $type,
            authMethod: $authMethod,
            ipAddress: $ipAddress,
            userAgent: $userAgent,
            createdAt: new DateTimeImmutable('now', new DateTimeZone('UTC')),
        );
        $this->nextId++;
        $this->records[] = $record;

        return $record->id;
    }

    public function listForAccount(int $accountId, int $limit = 50, int $offset = 0): array
    {
        if ($limit < 1 || $limit > 200) {
            throw new InvalidArgumentException('Security event listing limit must be between 1 and 200.');
        }

        if ($offset < 0 || $offset > 10000) {
            throw new InvalidArgumentException('Security event listing offset must be between 0 and 10000.');
        }

        $own = array_values(array_filter(
            $this->records,
            static fn (SecurityEventRecord $record): bool => $record->accountId === $accountId,
        ));
        usort(
            $own,
            static function (SecurityEventRecord $left, SecurityEventRecord $right): int {
                $byDate = $right->createdAt->getTimestamp() <=> $left->createdAt->getTimestamp();

                return $byDate !== 0 ? $byDate : ($right->id <=> $left->id);
            },
        );

        return array_slice($own, $offset, $limit);
    }


    public function listForAccountAfter(
        int $accountId,
        int $limit,
        ?\App\Auth\SecurityEventRecord $cursor = null,
    ): array {
        $rows = [];
        foreach ($this->records as $record) {
            if ($record->accountId !== $accountId) {
                continue;
            }
            if ($cursor !== null) {
                $cmp = $record->createdAt <=> $cursor->createdAt;
                if ($cmp > 0 || ($cmp === 0 && $record->id >= $cursor->id)) {
                    continue;
                }
            }
            $rows[] = $record;
        }
        usort($rows, static fn (\App\Auth\SecurityEventRecord $a, \App\Auth\SecurityEventRecord $b): int => [$b->createdAt, $b->id] <=> [$a->createdAt, $a->id]);

        return array_slice($rows, 0, $limit);
    }

    public function anonymizeForAccount(int $accountId): int
    {
        return 0;
    }

    public function purgeExpired(DateTimeImmutable $before): int
    {
        return 0;
    }
}

/**
 * In-memory admin account flags for the audit viewer tests.
 */
final class AuditViewerFakeAdmins implements AdminAccountRepositoryInterface
{
    /**
     * @var list<int>
     */
    private array $adminIds = [];

    public function isAdmin(int $accountId): bool
    {
        return in_array($accountId, $this->adminIds, true);
    }

    public function grant(int $accountId, ?string $grantedBy, DateTimeImmutable $now): void
    {
        if (!in_array($accountId, $this->adminIds, true)) {
            $this->adminIds[] = $accountId;
        }
    }

    public function revoke(int $accountId): void
    {
        $this->adminIds = array_values(array_filter(
            $this->adminIds,
            static fn (int $id): bool => $id !== $accountId,
        ));
    }

    public function listAdminIds(): array
    {
        return $this->adminIds;
    }
}
