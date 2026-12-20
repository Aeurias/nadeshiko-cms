<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\Characters\BotExclusionService;
use App\RateLimit\RateLimitScope;
use App\Tool\ToolCommandException;

final class PlayerToolsAccessTest extends PlayerToolsTestCase
{
    public function testUnauthenticatedShowAndActionsAnswer401(): void
    {
        $show = $this->handler->show($this->getRequest('/tools'), $this->response());
        self::assertSame(401, $show->getStatusCode());
        self::assertStringContainsString('"error":"authentication_required"', (string) $show->getBody());

        $action = $this->handler->unstuck(
            $this->postRequest('/tools/unstuck', [], [
                '_csrf' => 'whatever',
                'character' => 'Testname',
            ]),
            $this->response(),
        );
        self::assertSame(401, $action->getStatusCode());
        self::assertStringContainsString('"error":"authentication_required"', (string) $action->getBody());
        self::assertSame([], $this->executor->commands);
    }

    public function testShowListsOwnCharactersWithSessionCsrfToken(): void
    {
        $current = $this->sessionService->create(42, 'password');

        $response = $this->handler->show(
            $this->getRequest('/tools', $this->sessionCookies($current)),
            $this->response(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('tools/player-tools.twig', $this->lastTemplate);
        self::assertSame($current->rawCsrfToken, $this->lastPageData['csrf_token'] ?? null);

        $characters = $this->lastPageData['characters'] ?? null;
        self::assertIsArray($characters);
        self::assertSame(['Testname'], array_column($characters, 'name'));
        self::assertSame(80, $characters[0]['level'] ?? null);
        self::assertSame([], $this->lastPageData['history'] ?? null);
    }

    public function testShowHidesBotExcludedCharacters(): void
    {
        $this->characters->add($this->character(guid: 13, accountId: 42, name: 'Botty'));
        $this->botRepository->excludedGuids = [13];
        $handler = $this->makeHandler(new BotExclusionService($this->botRepository));

        $current = $this->sessionService->create(42, 'password');
        $response = $handler->show(
            $this->getRequest('/tools', $this->sessionCookies($current)),
            $this->response(),
        );

        self::assertSame(200, $response->getStatusCode());
        $characters = $this->lastPageData['characters'] ?? null;
        self::assertIsArray($characters);
        self::assertSame(['Testname'], array_column($characters, 'name'));
    }

    public function testUnstuckWithBadCsrfAnswers400AndRunsNothing(): void
    {
        $current = $this->sessionService->create(42, 'password');

        $response = $this->handler->unstuck(
            $this->postRequest('/tools/unstuck', $this->sessionCookies($current), [
                '_csrf' => 'wrong-token',
                'character' => 'Testname',
            ]),
            $this->response(),
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('"error":"csrf_failed"', (string) $response->getBody());
        self::assertSame([], $this->executor->commands);
        self::assertSame(0, $this->limiter->check(RateLimitScope::ToolUnstuck->value, '42')->attempts);
    }

    public function testUnstuckSuccessRecordsCommandAndCountsTowardCooldown(): void
    {
        $current = $this->sessionService->create(42, 'password');

        $first = $this->handler->unstuck(
            $this->postRequest('/tools/unstuck', $this->sessionCookies($current), $this->signedInBody($current, [
                'character' => 'Testname',
            ])),
            $this->response(),
        );
        self::assertSame(200, $first->getStatusCode());
        self::assertStringContainsString('"status":"ok"', (string) $first->getBody());
        $commandsAfterFirst = $this->executor->commands;
        self::assertSame(['.unstuck Testname'], $commandsAfterFirst);
        self::assertSame(1, $this->limiter->check(RateLimitScope::ToolUnstuck->value, '42')->attempts);

        // The second immediate attempt is still inside the free attempts.
        $second = $this->handler->unstuck(
            $this->postRequest('/tools/unstuck', $this->sessionCookies($current), $this->signedInBody($current, [
                'character' => 'Testname',
            ])),
            $this->response(),
        );
        self::assertSame(200, $second->getStatusCode());
        self::assertCount(2, $this->executor->commands);
        self::assertSame(2, $this->limiter->check(RateLimitScope::ToolUnstuck->value, '42')->attempts);

        // Once the limiter is seeded into its delay band, the next
        // attempt is answered 429 and no command runs.
        $this->limiter->recordFailure(RateLimitScope::ToolUnstuck->value, '42');
        $blocked = $this->handler->unstuck(
            $this->postRequest('/tools/unstuck', $this->sessionCookies($current), $this->signedInBody($current, [
                'character' => 'Testname',
            ])),
            $this->response(),
        );
        self::assertSame(429, $blocked->getStatusCode());
        self::assertStringContainsString('"error":"rate_limited"', (string) $blocked->getBody());
        self::assertStringContainsString('"retry_after":2', (string) $blocked->getBody());
    }

    public function testForeignAndMissingCharactersGetIdentical404(): void
    {
        $current = $this->sessionService->create(42, 'password');

        $foreign = $this->handler->unstuck(
            $this->postRequest('/tools/unstuck', $this->sessionCookies($current), $this->signedInBody($current, [
                'character' => 'Othername',
            ])),
            $this->response(),
        );
        self::assertSame(404, $foreign->getStatusCode());
        self::assertStringContainsString('"error":"character_not_found"', (string) $foreign->getBody());

        $missing = $this->handler->unstuck(
            $this->postRequest('/tools/unstuck', $this->sessionCookies($current), $this->signedInBody($current, [
                'character' => 'Missingname',
            ])),
            $this->response(),
        );
        self::assertSame(404, $missing->getStatusCode());
        self::assertSame((string) $foreign->getBody(), (string) $missing->getBody());
        self::assertSame([], $this->executor->commands);

        // Completed access refusals count against the cooldown.
        self::assertSame(2, $this->limiter->check(RateLimitScope::ToolUnstuck->value, '42')->attempts);
    }

    public function testInvalidCharacterNameAnswers400WithoutCounting(): void
    {
        $current = $this->sessionService->create(42, 'password');

        $response = $this->handler->unstuck(
            $this->postRequest('/tools/unstuck', $this->sessionCookies($current), $this->signedInBody($current, [
                'character' => 'Bad Name!',
            ])),
            $this->response(),
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('"error":"invalid_character"', (string) $response->getBody());
        self::assertSame([], $this->executor->commands);
        self::assertSame(0, $this->limiter->check(RateLimitScope::ToolUnstuck->value, '42')->attempts);
    }

    public function testCommandFailureAnswers502ScrubbedAndCounts(): void
    {
        $this->executor->toThrow = new ToolCommandException('SOAP command failed.');
        $current = $this->sessionService->create(42, 'password');

        $response = $this->handler->unstuck(
            $this->postRequest('/tools/unstuck', $this->sessionCookies($current), $this->signedInBody($current, [
                'character' => 'Testname',
            ])),
            $this->response(),
        );

        self::assertSame(502, $response->getStatusCode());
        self::assertStringContainsString('"error":"tool_failed"', (string) $response->getBody());
        self::assertStringNotContainsString('SOAP', (string) $response->getBody());
        self::assertSame(1, $this->limiter->check(RateLimitScope::ToolUnstuck->value, '42')->attempts);
        self::assertCount(1, $this->audit->records);
        self::assertFalse($this->audit->records[0]->success);
    }

    public function testNewActionsAnswer401WhenUnauthenticated(): void
    {
        $body = ['_csrf' => 'whatever', 'character' => 'Testname'];
        $responses = [
            $this->handler->rename($this->postRequest('/tools/rename', [], $body), $this->response()),
            $this->handler->customise($this->postRequest('/tools/customise', [], $body), $this->response()),
            $this->handler->raceChange($this->postRequest('/tools/race-change', [], $body), $this->response()),
            $this->handler->deletedRestore($this->postRequest('/tools/deleted-restore', [], $body), $this->response()),
        ];

        foreach ($responses as $response) {
            self::assertSame(401, $response->getStatusCode());
        }

        self::assertSame([], $this->executor->commands);
    }
}
