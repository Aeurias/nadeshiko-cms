<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

final class PlayerToolsTogglesTest extends PlayerToolsTestCase
{
    public function testRenameIsDisabledByDefaultAndAnswers403WithoutRunning(): void
    {
        $current = $this->sessionService->create(42, 'password');

        $response = $this->handler->rename(
            $this->postRequest('/tools/rename', $this->sessionCookies($current), $this->signedInBody($current, [
                'character' => 'Testname',
            ])),
            $this->response(),
        );

        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString('"error":"tool_disabled"', (string) $response->getBody());
        self::assertSame([], $this->executor->commands);
    }

    public function testRenameEnabledBySettingRunsVerifiedCommand(): void
    {
        $this->settings->setPlain('tool.rename.enabled', '1');
        $current = $this->sessionService->create(42, 'password');

        $response = $this->handler->rename(
            $this->postRequest('/tools/rename', $this->sessionCookies($current), $this->signedInBody($current, [
                'character' => 'Testname',
            ])),
            $this->response(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"status":"ok"', (string) $response->getBody());
        self::assertSame(['.character rename Testname'], $this->executor->commands);
        self::assertSame('character.rename', $this->audit->records[0]->tool);
    }

    public function testCustomiseIsEnabledByDefaultAndRunsVerifiedCommand(): void
    {
        $current = $this->sessionService->create(42, 'password');

        $response = $this->handler->customise(
            $this->postRequest('/tools/customise', $this->sessionCookies($current), $this->signedInBody($current, [
                'character' => 'Testname',
            ])),
            $this->response(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['.character customize Testname'], $this->executor->commands);
        self::assertSame('character.customise', $this->audit->records[0]->tool);
    }

    public function testCustomiseExplicitlyDisabledAnswers403WithoutRunning(): void
    {
        $this->settings->setPlain('tool.customise.enabled', '0');
        $current = $this->sessionService->create(42, 'password');

        $response = $this->handler->customise(
            $this->postRequest('/tools/customise', $this->sessionCookies($current), $this->signedInBody($current, [
                'character' => 'Testname',
            ])),
            $this->response(),
        );

        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString('"error":"tool_disabled"', (string) $response->getBody());
        self::assertSame([], $this->executor->commands);
    }

    public function testRaceChangeIsDisabledByDefaultAndAnswers403WithoutRunning(): void
    {
        $current = $this->sessionService->create(42, 'password');

        $response = $this->handler->raceChange(
            $this->postRequest('/tools/race-change', $this->sessionCookies($current), $this->signedInBody($current, [
                'character' => 'Testname',
            ])),
            $this->response(),
        );

        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString('"error":"tool_disabled"', (string) $response->getBody());
        self::assertSame([], $this->executor->commands);
    }

    public function testRaceChangeEnabledBySettingRunsVerifiedFactionChangeCommand(): void
    {
        $this->settings->setPlain('tool.racechange.enabled', '1');
        $current = $this->sessionService->create(42, 'password');

        $response = $this->handler->raceChange(
            $this->postRequest('/tools/race-change', $this->sessionCookies($current), $this->signedInBody($current, [
                'character' => 'Testname',
            ])),
            $this->response(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['.character changefaction Testname'], $this->executor->commands);
        self::assertSame('character.factionchange', $this->audit->records[0]->tool);
    }

    public function testDeletedRestoreEnabledBySettingListsThenRestoresOwnCharacterByGuid(): void
    {
        $this->settings->setPlain('tool.deletedrestore.enabled', '1');
        $this->executor->reply = "GUID: 77 Name: Deletedname Level: 80 Account: TESTER (42) Date: 2026-01-06 22:10:50\n";
        $current = $this->sessionService->create(42, 'password');

        $response = $this->handler->deletedRestore(
            $this->postRequest('/tools/deleted-restore', $this->sessionCookies($current), $this->signedInBody($current, [
                'character' => 'Deletedname',
            ])),
            $this->response(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            ['.character deleted list Deletedname', '.character deleted restore 77'],
            $this->executor->commands,
        );
        self::assertCount(1, $this->audit->records);
        self::assertSame('character.deleted_restore', $this->audit->records[0]->tool);
        self::assertSame(77, $this->audit->records[0]->itemId);
    }

    public function testDeletedRestoreIsDisabledByDefaultAndAnswers403WithoutRunning(): void
    {
        $current = $this->sessionService->create(42, 'password');

        $response = $this->handler->deletedRestore(
            $this->postRequest('/tools/deleted-restore', $this->sessionCookies($current), $this->signedInBody($current, [
                'character' => 'Deletedname',
            ])),
            $this->response(),
        );

        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString('"error":"tool_disabled"', (string) $response->getBody());
        self::assertSame([], $this->executor->commands);
    }
}
