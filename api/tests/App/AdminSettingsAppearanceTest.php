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
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Views\Twig;

final class AdminSettingsAppearanceTest extends AdminSettingsHandlerTestCase
{
    public function testEveryValidThemeSavesLowercase(): void
    {
        foreach (['system', 'light', 'dark', 'DARK'] as $posted) {
            $created = $this->sessionService->create(42, 'password');
            $response = $this->post(
                '/admin/settings',
                $this->sessionCookies($created),
                $this->validBody($created->rawCsrfToken, ['appearance_theme' => $posted]),
            );

            self::assertSame(303, $response->getStatusCode(), $posted);
            self::assertSame(strtolower($posted), $this->settings->getPlain('appearance.theme'), $posted);
        }
    }

    public function testAnInvalidThemeRejectsTheWholeSaveWithNothingWritten(): void
    {
        $this->settings->setPlain('appearance.theme', 'dark');
        $this->settings->setPlain('realm.display_name', 'Original Realm');
        $savesBefore = $this->settingsRepository->saveAllCalls;

        $created = $this->sessionService->create(42, 'password');
        $response = $this->post(
            '/admin/settings',
            $this->sessionCookies($created),
            $this->validBody($created->rawCsrfToken, [
                'appearance_theme' => 'midnight',
                'realm_display_name' => 'Changed Realm Should Not Save',
            ]),
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('"error":"invalid_settings"', (string) $response->getBody());
        self::assertSame('dark', $this->settings->getPlain('appearance.theme'));
        self::assertSame('Original Realm', $this->settings->getPlain('realm.display_name'));
        self::assertSame($savesBefore, $this->settingsRepository->saveAllCalls);
    }

    public function testAnUnsetThemeReadsAsSystem(): void
    {
        $data = (new SettingsFormReader($this->settings))->formData('csrf-value');

        self::assertSame('system', $data['appearance_theme']);
    }

    public function testAnUnsetMailTransportReadsAsTheDefaultChoice(): void
    {
        // Regression: the form used to default to the literal 'null',
        // so a plain save stored it and silenced environment SMTP.
        $data = (new SettingsFormReader($this->settings))->formData('csrf-value');

        self::assertSame('', $data['mail_transport']);
    }

    public function testAStoredThemeReadsBackAndAnUnknownOneFallsBackToSystem(): void
    {
        $this->settings->setPlain('appearance.theme', 'Dark');
        self::assertSame('dark', (new SettingsFormReader($this->settings))->formData('csrf')['appearance_theme']);

        $this->settings->setPlain('appearance.theme', 'midnight');
        self::assertSame('system', (new SettingsFormReader($this->settings))->formData('csrf')['appearance_theme']);
    }

    public function testThePartialRendersARadioGroupWithTheStoredChoice(): void
    {
        $view = Twig::create($this->templatesPath(), [
            'cache' => false,
            'autoescape' => 'html',
        ]);
        $response = $view->render((new ResponseFactory())->createResponse(), 'admin/settings-appearance.twig', [
            'appearance_theme' => 'dark',
        ]);
        $body = (string) $response->getBody();

        self::assertSame(3, substr_count($body, 'type="radio"'));
        self::assertSame(3, substr_count($body, 'name="appearance_theme"'));
        foreach (['system', 'light', 'dark'] as $theme) {
            self::assertStringContainsString('value="' . $theme . '"', $body);
        }
        self::assertMatchesRegularExpression('/value="dark" checked/', $body);
    }
}
