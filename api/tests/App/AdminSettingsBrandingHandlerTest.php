<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\Settings\BrandingAssets;
use App\Tests\App\Support\AdminSettingsHandlerTestCase;

final class AdminSettingsBrandingHandlerTest extends AdminSettingsHandlerTestCase
{
    public function testEachKindUploadsAndStoresItsSetting(): void
    {
        $created = $this->sessionService->create(42, 'password');
        $body = $this->validBody($created->rawCsrfToken, [
            'realm_display_name' => 'Changed Realm',
            'wordmark_text' => 'Custom Wordmark',
            'wordmark_align' => 'center',
        ]);
        $response = $this->post(
            '/admin/settings',
            $this->sessionCookies($created),
            $body,
            [
                'wordmark_font' => $this->uploadedFile('my-font.woff2', self::woff2(), 'font/woff2'),
                'wordmark_image' => $this->uploadedFile('my-logo.png', self::png(), 'image/png'),
                'favicon' => $this->uploadedFile('my-tab.ico', self::ico(), 'image/x-icon'),
            ],
        );

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/admin/settings', substr($response->getHeaderLine('Location'), 0, 15));
        self::assertSame('Changed Realm', $this->settings->getPlain('realm.display_name'));
        self::assertSame('Custom Wordmark', $this->settings->getPlain('branding.wordmark_text'));
        self::assertSame('center', $this->settings->getPlain('branding.wordmark_align'));
        self::assertSame('wordmark-font.woff2', $this->settings->getPlain('branding.wordmark_font'));
        self::assertSame('wordmark-image.png', $this->settings->getPlain('branding.wordmark_image'));
        self::assertSame('favicon.ico', $this->settings->getPlain('branding.favicon'));
        self::assertFileExists($this->brandingDirectory . '/wordmark-font.woff2');
        self::assertFileExists($this->brandingDirectory . '/wordmark-image.png');
        self::assertFileExists($this->brandingDirectory . '/favicon.ico');
    }

    public function testAFailedUploadDoesNotBlockTheOtherKinds(): void
    {
        $created = $this->sessionService->create(42, 'password');
        $body = $this->validBody($created->rawCsrfToken, ['realm_display_name' => 'Changed Realm']);
        $response = $this->post(
            '/admin/settings',
            $this->sessionCookies($created),
            $body,
            [
                'wordmark_font' => $this->uploadedFile('fake.woff2', self::png(), 'font/woff2'),
                'favicon' => $this->uploadedFile('tab.ico', self::ico(), 'image/x-icon'),
            ],
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('Changed Realm', $this->settings->getPlain('realm.display_name'));
        self::assertSame('', $this->settings->getPlain('branding.wordmark_font', ''));
        self::assertSame('favicon.ico', $this->settings->getPlain('branding.favicon'));
        self::assertFileDoesNotExist($this->brandingDirectory . '/wordmark-font.woff2');
        self::assertFileExists($this->brandingDirectory . '/favicon.ico');

        $body = (string) $response->getBody();
        self::assertStringContainsString('Settings saved.', $body);
        self::assertStringContainsString('Wordmark font content does not match its file extension.', $body);
        self::assertStringContainsString('Tab icon updated.', $body);
    }

    public function testResetDeletesTheFileAndClearsTheSetting(): void
    {
        $this->storeDirectly(BrandingAssets::KIND_WORDMARK_FONT, 'font.woff2', self::woff2(), 'font/woff2');
        $this->storeDirectly(BrandingAssets::KIND_WORDMARK_IMAGE, 'logo.png', self::png(), 'image/png');
        $this->storeDirectly(BrandingAssets::KIND_FAVICON, 'tab.ico', self::ico(), 'image/x-icon');

        $created = $this->sessionService->create(42, 'password');
        $body = $this->validBody($created->rawCsrfToken, [
            'reset_wordmark_font' => '1',
            'reset_wordmark_image' => '1',
        ]);
        $response = $this->post(
            '/admin/settings',
            $this->sessionCookies($created),
            $body,
        );

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/admin/settings', substr($response->getHeaderLine('Location'), 0, 15));
        self::assertSame('', $this->settings->getPlain('branding.wordmark_font', ''));
        self::assertSame('', $this->settings->getPlain('branding.wordmark_image', ''));
        self::assertSame('favicon.ico', $this->settings->getPlain('branding.favicon'));
        self::assertFileDoesNotExist($this->brandingDirectory . '/wordmark-font.woff2');
        self::assertFileDoesNotExist($this->brandingDirectory . '/wordmark-image.png');
        self::assertFileExists($this->brandingDirectory . '/favicon.ico');
    }

    public function testAnInvalidCsrfTokenMakesNoWrite(): void
    {
        $created = $this->sessionService->create(42, 'password');
        $response = $this->post(
            '/admin/settings',
            $this->sessionCookies($created),
            ['_csrf' => 'wrong-token'],
            ['favicon' => $this->uploadedFile('tab.ico', self::ico(), 'image/x-icon')],
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('"error":"csrf_failed"', (string) $response->getBody());
        self::assertSame('', $this->settings->getPlain('branding.favicon', ''));
        self::assertFileDoesNotExist($this->brandingDirectory . '/favicon.ico');
    }

    public function testThePartialRendersStoredStateAndPreviews(): void
    {
        $this->storeDirectly(BrandingAssets::KIND_WORDMARK_FONT, 'font.woff2', self::woff2(), 'font/woff2');
        $this->storeDirectly(BrandingAssets::KIND_WORDMARK_IMAGE, 'logo.png', self::png(), 'image/png');
        $this->storeDirectly(BrandingAssets::KIND_FAVICON, 'tab.ico', self::ico(), 'image/x-icon');

        $created = $this->sessionService->create(42, 'password');
        $response = $this->get('/admin/settings', $this->sessionCookies($created));
        $body = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(3, substr_count($body, 'type="file"'));
        self::assertStringContainsString('action="/admin/settings" enctype="multipart/form-data"', $body);
        self::assertStringNotContainsString('/admin/settings/branding', $body);
        self::assertSame(1, substr_count($body, '<form'));
        self::assertSame(1, substr_count($body, '>Save settings</button>'));
        self::assertStringNotContainsString('Save branding', $body);
        self::assertStringContainsString('name="wordmark_font"', $body);
        self::assertStringContainsString('name="wordmark_image"', $body);
        self::assertStringContainsString('name="favicon"', $body);
        self::assertStringContainsString('name="reset_wordmark_font"', $body);
        self::assertStringContainsString('name="reset_wordmark_image"', $body);
        self::assertStringContainsString('name="reset_favicon"', $body);
        self::assertStringContainsString("@font-face", $body);
        self::assertStringContainsString("src: url('/branding/wordmark_font')", $body);
        self::assertStringContainsString('src="/branding/wordmark_image"', $body);
        self::assertStringContainsString('src="/branding/favicon"', $body);
    }

    public function testTheServingRouteReturnsStoredFilesAnd404sOtherwise(): void
    {
        $this->storeDirectly(BrandingAssets::KIND_FAVICON, 'tab.ico', self::ico(), 'image/x-icon');

        $response = $this->get('/branding/favicon');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('image/x-icon', $response->getHeaderLine('Content-Type'));
        self::assertSame(self::ico(), (string) $response->getBody());

        self::assertSame(404, $this->get('/branding/wordmark_font')->getStatusCode());
        self::assertSame(404, $this->get('/branding/shell')->getStatusCode());

        $this->settings->delete('branding.favicon');
        self::assertSame(404, $this->get('/branding/favicon')->getStatusCode());
    }

    public function testSavingMainSettingsWithoutBrandingFieldsKeepsStoredWordmark(): void
    {
        $this->settings->setPlain('branding.wordmark_text', 'Stored Wordmark');
        $this->settings->setPlain('branding.wordmark_align', 'right');

        $created = $this->sessionService->create(42, 'password');
        $response = $this->post(
            '/admin/settings',
            $this->sessionCookies($created),
            $this->validBody($created->rawCsrfToken, ['realm_display_name' => 'Changed Realm']),
        );

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('Changed Realm', $this->settings->getPlain('realm.display_name'));
        self::assertSame('Stored Wordmark', $this->settings->getPlain('branding.wordmark_text'));
        self::assertSame('right', $this->settings->getPlain('branding.wordmark_align'));
    }

    public function testInvalidWordmarkFieldsAreReportedWhileMainSettingsSave(): void
    {
        $this->settings->setPlain('branding.wordmark_text', 'Stored Wordmark');
        $this->settings->setPlain('branding.wordmark_align', 'left');

        $created = $this->sessionService->create(42, 'password');
        $response = $this->post(
            '/admin/settings',
            $this->sessionCookies($created),
            $this->validBody($created->rawCsrfToken, [
                'realm_display_name' => 'Changed Realm',
                'wordmark_text' => str_repeat('a', 65),
                'wordmark_align' => 'sideways',
            ]),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('Changed Realm', $this->settings->getPlain('realm.display_name'));
        self::assertSame('Stored Wordmark', $this->settings->getPlain('branding.wordmark_text'));
        self::assertSame('left', $this->settings->getPlain('branding.wordmark_align'));
        $body = (string) $response->getBody();
        self::assertStringContainsString('The wordmark text must be 64 characters or fewer.', $body);
        self::assertStringContainsString('The wordmark alignment must be left, centre or right.', $body);
    }

    private function storeDirectly(string $kind, string $filename, string $contents, string $type): void
    {
        $stored = $this->branding->store($kind, $this->uploadedFile($filename, $contents, $type));
        $this->settings->setPlain(BrandingAssets::settingKey($kind), $stored);
    }

    private static function woff2(): string
    {
        return 'wOF2' . str_repeat("\x00", 16);
    }

    private static function png(): string
    {
        return "\x89PNG\r\n\x1a\n" . str_repeat("\x00", 16);
    }

    private static function ico(): string
    {
        return "\x00\x00\x01\x00" . str_repeat("\x00", 16);
    }
}
