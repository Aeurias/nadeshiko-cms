<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\Settings\DesignTokens;
use App\Settings\SettingsFormReader;
use App\Tests\App\Support\AdminSettingsHandlerTestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Views\Twig;

final class AdminSettingsDesignTokensTest extends AdminSettingsHandlerTestCase
{
    public function testSaveStoresLowercasedTokenOverrides(): void
    {
        $created = $this->sessionService->create(42, 'password');
        $response = $this->post('/admin/settings', $this->sessionCookies($created), $this->validBody(
            $created->rawCsrfToken,
            [
                'tokens_accent' => '#ABC',
                'tokens_text_dark' => '#112233',
            ],
        ));

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/admin/settings', substr($response->getHeaderLine('Location'), 0, 15));
        self::assertSame('#abc', $this->settings->getPlain('design.tokens.accent'));
        self::assertSame('#112233', $this->settings->getPlain('design.tokens.text-dark'));
        self::assertFalse($this->settings->has('design.tokens.accent-dark'));
    }

    public function testInvalidTokenRejectsTheWholeSave(): void
    {
        $this->settings->setPlain('realm.display_name', 'Original Realm');
        $this->settings->setPlain('design.tokens.accent', '#abc');

        $created = $this->sessionService->create(42, 'password');
        $response = $this->post('/admin/settings', $this->sessionCookies($created), $this->validBody(
            $created->rawCsrfToken,
            [
                'realm_display_name' => 'Changed Realm Should Not Save',
                'tokens_accent' => '#123456',
                'tokens_text' => 'not-a-colour',
            ],
        ));

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('"error":"invalid_settings"', (string) $response->getBody());
        self::assertSame('Original Realm', $this->settings->getPlain('realm.display_name'));
        self::assertSame('#abc', $this->settings->getPlain('design.tokens.accent'));
        self::assertFalse($this->settings->has('design.tokens.text'));
    }

    public function testUnknownTokenFieldsAreIgnored(): void
    {
        $created = $this->sessionService->create(42, 'password');
        $response = $this->post('/admin/settings', $this->sessionCookies($created), $this->validBody(
            $created->rawCsrfToken,
            ['tokens_brand' => '#fff'],
        ));

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/admin/settings', substr($response->getHeaderLine('Location'), 0, 15));
        self::assertFalse($this->settings->has('design.tokens.brand'));
    }

    public function testEmptyTokenClearsTheStoredOverride(): void
    {
        $this->settings->setPlain('design.tokens.accent', '#abc');

        $created = $this->sessionService->create(42, 'password');
        $response = $this->post('/admin/settings', $this->sessionCookies($created), $this->validBody(
            $created->rawCsrfToken,
            ['tokens_accent' => ''],
        ));

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/admin/settings', substr($response->getHeaderLine('Location'), 0, 15));
        self::assertNull($this->settings->getPlain('design.tokens.accent'));
    }

    public function testResetCheckboxClearsTheStoredOverride(): void
    {
        $this->settings->setPlain('design.tokens.border', '#abc');

        $created = $this->sessionService->create(42, 'password');
        $response = $this->post('/admin/settings', $this->sessionCookies($created), $this->validBody(
            $created->rawCsrfToken,
            [
                'tokens_border' => '#fff',
                'reset_tokens_border' => '1',
            ],
        ));

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/admin/settings', substr($response->getHeaderLine('Location'), 0, 15));
        self::assertNull($this->settings->getPlain('design.tokens.border'));
    }

    public function testAbsentTokenFieldKeepsTheStoredOverride(): void
    {
        $this->settings->setPlain('design.tokens.surface', '#abc');

        $created = $this->sessionService->create(42, 'password');
        $response = $this->post(
            '/admin/settings',
            $this->sessionCookies($created),
            $this->validBody($created->rawCsrfToken),
        );

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/admin/settings', substr($response->getHeaderLine('Location'), 0, 15));
        self::assertSame('#abc', $this->settings->getPlain('design.tokens.surface'));
    }

    public function testTokenOverridesJoinTheSingleBulkSave(): void
    {
        $created = $this->sessionService->create(42, 'password');
        $response = $this->post('/admin/settings', $this->sessionCookies($created), $this->validBody(
            $created->rawCsrfToken,
            ['tokens_accent' => '#abc'],
        ));

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/admin/settings', substr($response->getHeaderLine('Location'), 0, 15));
        self::assertSame(1, $this->settingsRepository->saveAllCalls);

        $saved = [];
        foreach ($this->settingsRepository->lastSavedRecords as $record) {
            $saved[$record->key] = $record;
        }

        self::assertArrayHasKey('design.tokens.accent', $saved);
        self::assertSame('#abc', $saved['design.tokens.accent']->valueText);
        self::assertFalse($saved['design.tokens.accent']->isSecret);
    }

    public function testTheReaderSuppliesOneFieldPerTokenWithoutAnotherSettingsLoad(): void
    {
        $this->settings->setPlain('design.tokens.border', '#123456');
        $callsBefore = $this->settingsRepository->listAllCalls;

        $data = (new SettingsFormReader($this->settings))->formData('csrf-value');

        self::assertSame($callsBefore + 1, $this->settingsRepository->listAllCalls);
        $tokens = $data['design_tokens'];
        self::assertIsArray($tokens);
        self::assertCount(10, $tokens);

        $border = $tokens[4];
        self::assertSame('border', $border['name']);
        self::assertSame('tokens_border', $border['post_key']);
        self::assertSame('reset_tokens_border', $border['reset_key']);
        self::assertSame('#123456', $border['value']);
    }

    public function testThePartialRendersColourPickersTextFieldsAndResets(): void
    {
        $this->settings->setPlain('design.tokens.accent', '#abc');

        $view = Twig::create($this->templatesPath(), [
            'cache' => false,
            'autoescape' => 'html',
        ]);
        $response = $view->render((new ResponseFactory())->createResponse(), 'admin/settings-tokens.twig', [
            'design_tokens' => DesignTokens::formFields($this->settings),
        ]);
        $body = (string) $response->getBody();

        self::assertSame(10, substr_count($body, 'type="color"'));
        self::assertSame(10, substr_count($body, 'type="text"'));
        self::assertSame(10, substr_count($body, 'type="checkbox"'));
        self::assertStringContainsString('name="tokens_accent"', $body);
        self::assertStringContainsString('value="#abc"', $body);
        self::assertStringContainsString('name="reset_tokens_accent"', $body);
        self::assertStringContainsString('Leave a token empty to use the engine default', $body);
    }
}
