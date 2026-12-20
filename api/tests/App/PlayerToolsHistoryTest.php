<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\Tool\ToolCommandException;

final class PlayerToolsHistoryTest extends PlayerToolsTestCase
{
    public function testHistoryListsOnlyOwnToolRunsNewestFirst(): void
    {
        $this->audit->record(42, 'character.rename', 'Testname', null, true, null, $this->now);
        $this->audit->record(99, 'character.rename', 'Othername', null, true, null, $this->now);
        $this->audit->record(42, 'character.customise', 'Testname', null, false, 'ToolCommandException', $this->now);
        $current = $this->sessionService->create(42, 'password');

        $response = $this->handler->history(
            $this->getRequest('/tools/history', $this->sessionCookies($current)),
            $this->response(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('tools/player-tools.twig', $this->lastTemplate);
        $history = $this->lastPageData['history'] ?? null;
        self::assertIsArray($history);
        self::assertCount(2, $history);
        self::assertSame('character.customise', $history[0]['tool'] ?? null);
        self::assertFalse($history[0]['success'] ?? null);
        self::assertSame('character.rename', $history[1]['tool'] ?? null);
        self::assertSame('2026-12-16 12:00:00', $history[1]['created_at'] ?? null);
    }

    public function testHistoryAnswers401WhenUnauthenticated(): void
    {
        $response = $this->handler->history($this->getRequest('/tools/history'), $this->response());

        self::assertSame(401, $response->getStatusCode());
        self::assertStringContainsString('"error":"authentication_required"', (string) $response->getBody());
    }
}
