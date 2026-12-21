<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Leaderboard;

use App\App\Http\AuthPageRenderer;
use App\App\Http\HttpSupport;
use App\App\Http\LeaderboardsHandler;
use App\App\Http\ProfileSessionResolver;
use App\Auth\TokenService;
use App\Auth\TurnstileVerificationResult;
use App\Auth\TurnstileVerifierInterface;
use App\Leaderboard\LeaderboardBuilderService;
use App\Leaderboard\LeaderboardEntryRecord;
use App\Session\CreatedSession;
use App\Session\CsrfService;
use App\Session\SessionService;
use App\Tests\App\HomeFakeCharacterRepository;
use App\Tests\Auth\InMemorySessionRepository;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;

final class LeaderboardsHandlerTest extends TestCase
{
    private SessionService $sessionService;

    private LeaderboardsHandler $handler;

    private ProfileSessionResolver $resolver;

    private AuthPageRenderer $pages;

    private FakeLeaderboardRepository $boards;

    private string $lastTemplate = '';

    /**
     * @var array<string, mixed>
     */
    private array $lastPageData = [];

    private DateTimeImmutable $now;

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
        $csrf = new CsrfService(static fn (): string => 'test-app-key');
        $http = new HttpSupport($csrf, $this->sessionService, new LeaderboardsFakeTurnstile());
        $resolver = new ProfileSessionResolver($this->sessionService, $http);
        $this->resolver = $resolver;

        $pageRenderer = function (string $template, array $data): string {
            $this->lastTemplate = $template;
            $this->lastPageData = $data;

            $view = Twig::create($this->templatesPath(), [
                'cache' => false,
                'autoescape' => 'html',
            ]);
            $pageResponse = $this->response();
            $view->render($pageResponse, $template, $data);
            $pageResponse->getBody()->rewind();

            return (string) $pageResponse->getBody();
        };
        $pages = new AuthPageRenderer($csrf, $pageRenderer);
        $this->pages = $pages;

        $this->boards = new FakeLeaderboardRepository();
        $this->handler = new LeaderboardsHandler($resolver, $this->boards, $pages);
    }

    public function testUnauthenticatedRequestGets401WithoutRendering(): void
    {
        $response = $this->handler->show($this->getRequest('/boards'), $this->response());

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertStringContainsString('"error":"authentication_required"', (string) $response->getBody());
        self::assertSame('', $this->lastTemplate);
    }

    public function testSignedInRequestRendersEveryBoardSection(): void
    {
        $this->seedBoards();
        $current = $this->sessionService->create(42, 'password');

        $response = $this->handler->show(
            $this->getRequest('/boards', $this->sessionCookies($current)),
            $this->response(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('boards/boards.twig', $this->lastTemplate);

        $level = $this->lastPageData['level_entries'] ?? null;
        self::assertIsArray($level);
        self::assertSame(80, $level[0]['level'] ?? null);
        self::assertSame(2, $level[0]['total_time_hours'] ?? null);
        self::assertSame(77, $level[0]['guild_id'] ?? null);

        $achievements = $this->lastPageData['achievement_entries'] ?? null;
        self::assertIsArray($achievements);
        self::assertSame(123, $achievements[0]['achievement_count'] ?? null);

        $raid = $this->lastPageData['raid_entries'] ?? null;
        self::assertIsArray($raid);
        self::assertSame('Icecrown Citadel', $raid[0]['tier_label'] ?? null);
        self::assertSame('2026-01-01 12:00:00', $raid[0]['achieved_at'] ?? null);

        $guilds = $this->lastPageData['guild_entries'] ?? null;
        self::assertIsArray($guilds);
        self::assertSame(77, $guilds[0]['guild_id'] ?? null);
        self::assertSame('Icecrown Citadel', $guilds[0]['tier_label'] ?? null);

        $body = (string) $response->getBody();
        self::assertStringContainsString('Highest level', $body);
        self::assertStringContainsString('Arthas', $body);
        self::assertStringContainsString('/armory/character/501', $body);
        self::assertStringContainsString('Guild #77', $body);
        self::assertStringContainsString('2 hours', $body);
        self::assertStringContainsString('Raid progression', $body);
        self::assertStringContainsString('Guild raid depth', $body);
        self::assertStringContainsString('current guild members only', $body);
    }

    public function testGuildColumnShowsGuildNamesWhenResolved(): void
    {
        $this->seedBoards();
        $characters = new HomeFakeCharacterRepository();
        $characters->guildNames = [77 => 'Yuru Camp'];
        $this->handler = new LeaderboardsHandler($this->resolver, $this->boards, $this->pages, $characters);
        $current = $this->sessionService->create(42, 'password');

        $response = $this->handler->show(
            $this->getRequest('/boards', $this->sessionCookies($current)),
            $this->response(),
        );

        $body = (string) $response->getBody();
        self::assertStringContainsString('Yuru Camp', $body);
        self::assertStringNotContainsString('Guild #77', $body);
        self::assertSame([77 => 'Yuru Camp'], $this->lastPageData['guild_names'] ?? null);
    }

    public function testEmptyBoardsRenderEmptyStates(): void
    {
        $current = $this->sessionService->create(42, 'password');

        $response = $this->handler->show(
            $this->getRequest('/boards', $this->sessionCookies($current)),
            $this->response(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([], $this->lastPageData['level_entries'] ?? null);
        self::assertSame([], $this->lastPageData['raid_entries'] ?? null);
        self::assertSame([], $this->lastPageData['guild_entries'] ?? null);

        $body = (string) $response->getBody();
        self::assertStringContainsString('No characters have been recorded on this board yet.', $body);
        self::assertStringContainsString('No raid achievements have been recorded on this board yet.', $body);
        self::assertStringContainsString('No guild raid achievements have been recorded on this board yet.', $body);
    }

    public function testHostileSnapshotNamesAreEscaped(): void
    {
        $this->boards->boards[LeaderboardEntryRecord::BOARD_LEVEL] = [
            new LeaderboardEntryRecord(
                boardKey: LeaderboardEntryRecord::BOARD_LEVEL,
                characterGuid: 501,
                accountId: 42,
                guildId: null,
                characterName: '<script>',
                score: 80 * LeaderboardBuilderService::LEVEL_SCORE_MULTIPLIER + 3600,
                achievedAt: null,
            ),
        ];
        $current = $this->sessionService->create(42, 'password');

        $response = $this->handler->show(
            $this->getRequest('/boards', $this->sessionCookies($current)),
            $this->response(),
        );

        $body = (string) $response->getBody();
        self::assertStringContainsString('&lt;script&gt;', $body);
        self::assertStringNotContainsString('<script>', $body);
    }

    private function seedBoards(): void
    {
        $this->boards->boards[LeaderboardEntryRecord::BOARD_LEVEL] = [
            new LeaderboardEntryRecord(
                boardKey: LeaderboardEntryRecord::BOARD_LEVEL,
                characterGuid: 501,
                accountId: 42,
                guildId: 77,
                characterName: 'Arthas',
                score: 80 * LeaderboardBuilderService::LEVEL_SCORE_MULTIPLIER + 7200,
                achievedAt: null,
            ),
        ];
        $this->boards->boards[LeaderboardEntryRecord::BOARD_ACHIEVEMENT_COUNT] = [
            new LeaderboardEntryRecord(
                boardKey: LeaderboardEntryRecord::BOARD_ACHIEVEMENT_COUNT,
                characterGuid: 501,
                accountId: 42,
                guildId: 77,
                characterName: 'Arthas',
                score: 123,
                achievedAt: null,
            ),
        ];
        $this->boards->boards[LeaderboardEntryRecord::BOARD_RAID_PROGRESSION] = [
            new LeaderboardEntryRecord(
                boardKey: LeaderboardEntryRecord::BOARD_RAID_PROGRESSION,
                characterGuid: 501,
                accountId: 42,
                guildId: 77,
                characterName: 'Arthas',
                score: 4 * LeaderboardBuilderService::RAID_TIER_SCORE_MULTIPLIER,
                achievedAt: '2026-01-01 12:00:00',
            ),
        ];
        $this->boards->boards[LeaderboardEntryRecord::BOARD_GUILD_DEPTH] = [
            new LeaderboardEntryRecord(
                boardKey: LeaderboardEntryRecord::BOARD_GUILD_DEPTH,
                characterGuid: 501,
                accountId: 42,
                guildId: 77,
                characterName: 'Arthas',
                score: 4 * LeaderboardBuilderService::RAID_TIER_SCORE_MULTIPLIER,
                achievedAt: '2026-01-01 12:00:00',
            ),
        ];
    }

    private function response(): ResponseInterface
    {
        return (new ResponseFactory())->createResponse();
    }

    /**
     * @param array<string, string> $cookies
     */
    private function getRequest(string $path, array $cookies = []): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('GET', $path, [
            'REMOTE_ADDR' => '127.0.0.1',
        ])->withCookieParams($cookies);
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
        ];

        foreach ($candidates as $candidate) {
            if (is_file($candidate . '/boards/boards.twig')) {
                return $candidate;
            }
        }

        return $candidates[1];
    }
}

/**
 * Minimal always-pass Turnstile fake for handler tests.
 */
final class LeaderboardsFakeTurnstile implements TurnstileVerifierInterface
{
    public function verify(
        string $token,
        ?string $remoteIp = null,
        ?string $expectedAction = null,
        ?string $idempotencyKey = null,
    ): TurnstileVerificationResult {
        return TurnstileVerificationResult::succeeded('example.com', null);
    }
}
