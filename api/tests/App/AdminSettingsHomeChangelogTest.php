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

final class AdminSettingsHomeChangelogTest extends AdminSettingsHandlerTestCase
{
    public function testEveryValidDisplaySavesLowercase(): void
    {
        foreach (['full', 'title', 'hidden', 'TITLE'] as $posted) {
            $created = $this->sessionService->create(42, 'password');
            $response = $this->post(
                '/admin/settings',
                $this->sessionCookies($created),
                $this->validBody($created->rawCsrfToken, ['home_changelog_display' => $posted]),
            );

            self::assertSame(303, $response->getStatusCode(), $posted);
            self::assertSame(strtolower($posted), $this->settings->getPlain('home.changelog_display'), $posted);
        }
    }

    public function testAnInvalidDisplayRejectsTheWholeSaveWithNothingWritten(): void
    {
        $this->settings->setPlain('home.changelog_display', 'full');
        $this->settings->setPlain('realm.display_name', 'Original Realm');
        $savesBefore = $this->settingsRepository->saveAllCalls;

        $created = $this->sessionService->create(42, 'password');
        $response = $this->post(
            '/admin/settings',
            $this->sessionCookies($created),
            $this->validBody($created->rawCsrfToken, [
                'home_changelog_display' => 'compact',
                'realm_display_name' => 'Changed Realm Should Not Save',
            ]),
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('"error":"invalid_settings"', (string) $response->getBody());
        self::assertSame('full', $this->settings->getPlain('home.changelog_display'));
        self::assertSame('Original Realm', $this->settings->getPlain('realm.display_name'));
        self::assertSame($savesBefore, $this->settingsRepository->saveAllCalls);
    }

    public function testAnUnsetDisplayReadsAsFull(): void
    {
        $data = (new SettingsFormReader($this->settings))->formData('csrf-value');

        self::assertSame('full', $data['home_changelog_display']);
    }

    public function testStoredDisplayReadsBackAndUnknownValueFallsBackToFull(): void
    {
        $this->settings->setPlain('home.changelog_display', 'Title');
        self::assertSame('title', (new SettingsFormReader($this->settings))->formData('csrf')['home_changelog_display']);

        $this->settings->setPlain('home.changelog_display', 'compact');
        self::assertSame('full', (new SettingsFormReader($this->settings))->formData('csrf')['home_changelog_display']);
    }

    public function testSettingsPageRendersTheThreeDisplayChoices(): void
    {
        $created = $this->sessionService->create(42, 'password');
        $response = $this->get('/admin/settings', $this->sessionCookies($created));
        $body = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(3, substr_count($body, 'name="home_changelog_display"'));
        foreach (['full', 'title', 'hidden'] as $value) {
            self::assertStringContainsString('value="' . $value . '"', $body);
        }
        self::assertMatchesRegularExpression('/value="full" checked/', $body);
    }
}
