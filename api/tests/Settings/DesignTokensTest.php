<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Settings;

use App\Settings\DesignTokens;
use App\Settings\SettingsEncryption;
use App\Settings\SiteSettingRecord;
use App\Settings\SiteSettingsRepositoryInterface;
use App\Settings\SiteSettingsService;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class DesignTokensTest extends TestCase
{
    public function testTheAllowlistCoversTheSemanticAliasesInBothThemes(): void
    {
        self::assertSame([
            'accent',
            'accent-soft',
            'text',
            'surface',
            'border',
            'accent-dark',
            'accent-soft-dark',
            'text-dark',
            'surface-dark',
            'border-dark',
        ], DesignTokens::names());

        self::assertSame('design.tokens.accent-soft', DesignTokens::settingKey('accent-soft'));
        self::assertSame('tokens_accent_soft', DesignTokens::postKey('accent-soft'));
        self::assertSame('reset_tokens_accent_soft', DesignTokens::resetKey('accent-soft'));
        self::assertSame('Accent soft (dark)', DesignTokens::label('accent-soft-dark'));
    }

    public function testUnknownTokenNamesAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        DesignTokens::settingKey('brand');
    }

    public function testValidateAcceptsThreeAndSixDigitHexAndLowercases(): void
    {
        self::assertSame(
            ['accent' => '#abc', 'text' => '#aabbcc'],
            DesignTokens::validate(['tokens_accent' => '#ABC', 'tokens_text' => '#AaBbCc']),
        );
    }

    public function testValidateRejectsInvalidColours(): void
    {
        foreach (['red', '#ab', '#abcd', '#ggg', 'javascript:alert(1)'] as $invalid) {
            self::assertNull(DesignTokens::validate(['tokens_accent' => $invalid]), $invalid);
        }
    }

    public function testValidateRejectsANonStringValue(): void
    {
        self::assertNull(DesignTokens::validate(['tokens_accent' => ['#fff']]));
    }

    public function testValidateIgnoresUnknownAndAbsentFields(): void
    {
        self::assertSame([], DesignTokens::validate([]));
        self::assertSame([], DesignTokens::validate(['tokens_unknown' => '#fff']));
    }

    public function testValidateTreatsAnEmptyValueAsClear(): void
    {
        self::assertSame(['accent' => ''], DesignTokens::validate(['tokens_accent' => '']));
    }

    public function testValidateLetsResetWinOverTheTextValue(): void
    {
        self::assertSame(
            ['accent' => ''],
            DesignTokens::validate(['tokens_accent' => '#fff', 'reset_tokens_accent' => '1']),
        );
    }

    public function testRenderGroupsLightAndDarkOverrides(): void
    {
        self::assertSame(
            ":root {\n    --accent: #abcdef;\n}\n\n[data-theme=\"dark\"] {\n    --text: #123;\n}\n",
            DesignTokens::render(['accent' => '#ABCDEF', 'text-dark' => '#123']),
        );
    }

    public function testRenderSkipsInvalidAndUnknownOverrides(): void
    {
        self::assertSame('', DesignTokens::render(['accent' => 'red', 'unknown' => '#fff']));
    }

    public function testFormFieldsExposeStoredValuesAndAPickerColour(): void
    {
        $settings = $this->settings();
        $settings->setPlain('design.tokens.accent', '#ABC');

        $fields = DesignTokens::formFields($settings);
        $accent = $fields[0];

        self::assertCount(10, $fields);
        self::assertSame('accent', $accent['name']);
        self::assertSame('--accent', $accent['property']);
        self::assertSame('light', $accent['theme']);
        self::assertSame('#ABC', $accent['value']);
        self::assertSame('#aabbcc', $accent['colour']);
        self::assertSame(['accent' => '#ABC'], DesignTokens::storedOverrides($settings));
        self::assertSame(":root {\n    --accent: #abc;\n}\n", DesignTokens::renderStored($settings));
    }

    private function settings(): SiteSettingsService
    {
        return new SiteSettingsService(
            new DesignTokensFakeSettingsRepository(),
            new SettingsEncryption(static fn (): string => str_repeat('k', 32)),
        );
    }
}

final class DesignTokensFakeSettingsRepository implements SiteSettingsRepositoryInterface
{
    /**
     * @var array<string, SiteSettingRecord>
     */
    private array $records = [];

    public function get(string $key): ?SiteSettingRecord
    {
        return $this->records[$key] ?? null;
    }

    public function put(string $key, string $valueText, bool $isSecret, DateTimeImmutable $now): void
    {
        $this->records[$key] = new SiteSettingRecord($key, $isSecret, $valueText, $now);
    }

    public function delete(string $key): void
    {
        unset($this->records[$key]);
    }

    /**
     * @return list<string>
     */
    public function keys(): array
    {
        $keys = array_keys($this->records);
        sort($keys);

        return $keys;
    }

    /**
     * @return list<SiteSettingRecord>
     */
    public function listAll(): array
    {
        return array_values($this->records);
    }
}
