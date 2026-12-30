<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\Auth\SecurityEventRecord;
use App\Auth\SecurityEventType;
use App\Characters\CharacterRecord;

final class ProfileCharactersActivityTest extends ProfilePagesTestCase
{
    public function testCharactersShowBindsToSessionAccountFiltersBotsAndMapsNames(): void
    {
        $current = $this->sessionService->create(42, 'password');
        $this->characterRepository->recordsByAccountId[42] = [
            new CharacterRecord(
                guid: 501,
                accountId: 42,
                name: 'Arthas',
                level: 80,
                classId: 6,
                raceId: 1,
                gender: 0,
                guildId: null,
                online: true,
                totalTimeSeconds: 3600,
            ),
            new CharacterRecord(
                guid: 502,
                accountId: 42,
                name: 'Botty',
                level: 10,
                classId: 8,
                raceId: 10,
                gender: 1,
                guildId: null,
                online: false,
                totalTimeSeconds: 60,
            ),
            new CharacterRecord(
                guid: 503,
                accountId: 42,
                name: 'Mystery',
                level: 1,
                classId: 99,
                raceId: 99,
                gender: 0,
                guildId: null,
                online: false,
                totalTimeSeconds: 0,
            ),
        ];
        $this->characterRepository->recordsByAccountId[7] = [
            new CharacterRecord(
                guid: 701,
                accountId: 7,
                name: 'Neighbour',
                level: 5,
                classId: 1,
                raceId: 2,
                gender: 0,
                guildId: null,
                online: true,
                totalTimeSeconds: 10,
            ),
        ];
        $this->botRepository->excludedGuids = [502];

        $response = $this->charactersHandler->show(
            $this->getRequest('/profile/characters', $this->sessionCookies($current)),
            $this->response(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('profile/characters.twig', $this->lastTemplate);
        self::assertSame(42, $this->characterRepository->lastListAccountId);

        $characters = $this->lastPageData['characters'] ?? null;
        self::assertIsArray($characters);
        self::assertCount(2, $characters);
        self::assertSame(['Arthas', 'Mystery'], array_column($characters, 'name'));

        $arthas = $this->mapForName($characters, 'Arthas');
        self::assertSame(80, $arthas['level'] ?? null);
        self::assertSame('Death Knight', $arthas['class_name'] ?? null);
        self::assertSame('Human', $arthas['race_name'] ?? null);
        self::assertSame(6, $arthas['class_id'] ?? null);
        self::assertSame(1, $arthas['race_id'] ?? null);
        self::assertTrue($arthas['online'] ?? null);

        $mystery = $this->mapForName($characters, 'Mystery');
        self::assertSame('Unknown', $mystery['class_name'] ?? null);
        self::assertSame('Unknown', $mystery['race_name'] ?? null);
        self::assertSame(99, $mystery['class_id'] ?? null);
        self::assertSame(99, $mystery['race_id'] ?? null);
        self::assertFalse($mystery['online'] ?? null);
    }

    public function testCharactersShowHidesAllWhenAccountIsBotExcluded(): void
    {
        $current = $this->sessionService->create(42, 'password');
        $this->characterRepository->recordsByAccountId[42] = [
            new CharacterRecord(
                guid: 501,
                accountId: 42,
                name: 'Arthas',
                level: 80,
                classId: 6,
                raceId: 1,
                gender: 0,
                guildId: null,
                online: true,
                totalTimeSeconds: 3600,
            ),
        ];
        $this->botRepository->excludedAccountIds = [42];

        $response = $this->charactersHandler->show(
            $this->getRequest('/profile/characters', $this->sessionCookies($current)),
            $this->response(),
        );

        self::assertSame(200, $response->getStatusCode());
        $characters = $this->lastPageData['characters'] ?? null;
        self::assertIsArray($characters);
        self::assertSame([], $characters);
    }

    public function testSecurityActivityShowMapsEventsForSessionAccount(): void
    {
        $current = $this->sessionService->create(42, 'password');
        $this->securityRepository->records = [
            new SecurityEventRecord(
                id: 11,
                accountId: 42,
                canonicalUsername: 'PLAYERONE',
                eventType: SecurityEventType::LoginSuccess,
                authMethod: 'password',
                ipAddress: '203.0.113.9',
                userAgent: 'ProfileBrowser/1.0',
                createdAt: $this->now,
            ),
            new SecurityEventRecord(
                id: 12,
                accountId: 42,
                canonicalUsername: 'PLAYERONE',
                eventType: SecurityEventType::LoginFailure,
                authMethod: null,
                ipAddress: null,
                userAgent: null,
                createdAt: $this->now->modify('-1 hour'),
            ),
            new SecurityEventRecord(
                id: 13,
                accountId: 7,
                canonicalUsername: 'NEIGHBOUR',
                eventType: SecurityEventType::LoginSuccess,
                authMethod: 'password',
                ipAddress: '198.51.100.7',
                userAgent: 'NeighbourBrowser/3.0',
                createdAt: $this->now,
            ),
        ];

        $response = $this->securityHandler->show(
            $this->getRequest('/profile/security-activity', $this->sessionCookies($current)),
            $this->response(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('profile/security-activity.twig', $this->lastTemplate);
        self::assertSame(42, $this->securityRepository->lastListAccountId);
        self::assertSame(50, $this->securityRepository->lastListLimit);

        $events = $this->lastPageData['events'] ?? null;
        self::assertIsArray($events);
        self::assertCount(2, $events);

        $signedIn = $events[0] ?? null;
        self::assertIsArray($signedIn);
        self::assertSame('Signed in', $signedIn['event_label'] ?? null);
        self::assertSame('2026-12-16 12:00:00 UTC', $signedIn['created_at'] ?? null);
        self::assertSame('203.0.113.9', $signedIn['ip_address'] ?? null);
        self::assertSame('ProfileBrowser/1.0', $signedIn['user_agent'] ?? null);
        self::assertSame('password', $signedIn['auth_method'] ?? null);

        $failed = $events[1] ?? null;
        self::assertIsArray($failed);
        self::assertSame('Sign in failed', $failed['event_label'] ?? null);
        self::assertSame('2026-12-16 11:00:00 UTC', $failed['created_at'] ?? null);
        self::assertNull($failed['ip_address'] ?? null);
        self::assertNull($failed['auth_method'] ?? null);
    }

    public function testCharactersPassGeneratedIconsOnlyWhenFilesExist(): void
    {
        $publicDir = sys_get_temp_dir() . '/nadeshiko-cms-icons-' . bin2hex(random_bytes(4));
        mkdir($publicDir . '/assets/img/wow/class', 0777, true);
        file_put_contents($publicDir . '/assets/img/wow/class/6.webp', 'icon');

        $current = $this->sessionService->create(42, 'password');
        $this->characterRepository->recordsByAccountId[42] = [
            new CharacterRecord(
                guid: 501,
                accountId: 42,
                name: 'Arthas',
                level: 80,
                classId: 6,
                raceId: 1,
                gender: 0,
                guildId: null,
                online: true,
                totalTimeSeconds: 3600,
            ),
        ];
        $handler = new \App\App\Http\ProfileCharactersHandler(
            $this->resolver,
            $this->characterRepository,
            null,
            $this->pagesForSessions,
            $publicDir,
        );

        try {
            $response = $handler->show(
                $this->getRequest('/profile/characters', $this->sessionCookies($current)),
                $this->response(),
            );
            self::assertSame(200, $response->getStatusCode());
            $characters = $this->lastPageData['characters'] ?? null;
            self::assertIsArray($characters);
            $arthas = $this->mapForName($characters, 'Arthas');
            self::assertSame('/assets/img/wow/class/6.webp', $arthas['class_icon'] ?? null);
            self::assertNull($arthas['race_icon'] ?? null);

            unlink($publicDir . '/assets/img/wow/class/6.webp');
            $handler->show(
                $this->getRequest('/profile/characters', $this->sessionCookies($current)),
                $this->response(),
            );
            $cached = $this->mapForName($this->lastPageData['characters'] ?? [], 'Arthas');
            self::assertSame('/assets/img/wow/class/6.webp', $cached['class_icon'] ?? null);

            $fresh = new \App\App\Http\ProfileCharactersHandler(
                $this->resolver,
                $this->characterRepository,
                null,
                $this->pagesForSessions,
                $publicDir,
            );
            $fresh->show(
                $this->getRequest('/profile/characters', $this->sessionCookies($current)),
                $this->response(),
            );
            $missing = $this->mapForName($this->lastPageData['characters'] ?? [], 'Arthas');
            self::assertNull($missing['class_icon'] ?? null);
        } finally {
            @unlink($publicDir . '/assets/img/wow/class/6.webp');
            @rmdir($publicDir . '/assets/img/wow/class');
            @rmdir($publicDir . '/assets/img/wow');
            @rmdir($publicDir . '/assets/img');
            @rmdir($publicDir . '/assets');
            @rmdir($publicDir);
        }
    }
}
