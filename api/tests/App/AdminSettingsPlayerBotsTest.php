<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\Settings\SettingsFormReader;
use App\Tests\App\Support\AdminSettingsHandlerTestCase;

final class AdminSettingsPlayerBotsTest extends AdminSettingsHandlerTestCase
{
    public function testEverySwitchReadsAsOnByDefaultExceptTheGuildRoster(): void
    {
        $data = (new SettingsFormReader($this->settings))->formData('csrf-value');

        self::assertTrue($data['bots_enabled']);
        foreach (['bots_hide_online', 'bots_hide_map', 'bots_hide_leaderboards', 'bots_hide_armory', 'bots_hide_profile'] as $field) {
            self::assertTrue($data[$field], $field);
        }
        self::assertFalse($data['bots_hide_guild'], 'guild rosters list everyone by default');
    }

    public function testSaveWritesTheMasterAndSurfaceSwitches(): void
    {
        $created = $this->sessionService->create(42, 'password');
        $response = $this->post(
            '/admin/settings',
            $this->sessionCookies($created),
            $this->validBody($created->rawCsrfToken, [
                'bots_enabled' => '1',
                'bots_hide_online' => '1',
                'bots_hide_guild' => '1',
            ]),
        );

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('1', $this->settings->getPlain('bots.enabled'));
        self::assertSame('1', $this->settings->getPlain('bots.hide_online'));
        self::assertSame('0', $this->settings->getPlain('bots.hide_map'));
        self::assertSame('0', $this->settings->getPlain('bots.hide_leaderboards'));
        self::assertSame('1', $this->settings->getPlain('bots.hide_guild'));
        self::assertSame('0', $this->settings->getPlain('bots.hide_armory'));
        self::assertSame('0', $this->settings->getPlain('bots.hide_profile'));
    }

    public function testSaveWithTheMasterSwitchOffWritesZero(): void
    {
        $this->settings->setPlain('bots.enabled', '1');

        $created = $this->sessionService->create(42, 'password');
        $response = $this->post(
            '/admin/settings',
            $this->sessionCookies($created),
            $this->validBody($created->rawCsrfToken),
        );

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('0', $this->settings->getPlain('bots.enabled'));
    }

    public function testSettingsPageRendersThePlayerBotsTab(): void
    {
        $created = $this->sessionService->create(42, 'password');
        $response = $this->get('/admin/settings', $this->sessionCookies($created));
        $body = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('id="settings-tab-bots"', $body);
        self::assertStringContainsString('id="settings-bots"', $body);
        foreach (['bots_enabled', 'bots_hide_online', 'bots_hide_map', 'bots_hide_leaderboards', 'bots_hide_guild', 'bots_hide_armory', 'bots_hide_profile'] as $field) {
            self::assertSame(1, substr_count($body, 'name="' . $field . '"'), $field);
        }
    }
}
