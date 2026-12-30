<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use PHPUnit\Framework\TestCase;

final class ArmoryMobileLayoutStylesheetTest extends TestCase
{
    public function testArmoryOwnsItsMobileSheetLayout(): void
    {
        $armory = $this->publicFile('assets/css/armory-house.css');
        $responsive = $this->publicFile('assets/css/responsive.css');

        self::assertStringContainsString(
            "grid-template-columns: auto minmax(0, 1fr) auto;",
            $armory
        );
        self::assertStringContainsString(
            "grid-template-columns: repeat(2, 44px);",
            $armory
        );
        self::assertStringContainsString(
            "grid-template-columns: 44px minmax(0, 1fr) 44px;",
            $armory
        );

        $mobile = $this->mediaBlock($armory, '720px');
        self::assertStringContainsString("grid-template-columns: auto minmax(0, 1fr) auto;", $mobile);
        self::assertStringContainsString("grid-template-columns: repeat(2, 44px);", $mobile);
        $mediaPos = strpos($armory, '@media (max-width: 720px)');
        $baseSheetPos = strpos($armory, ".cms-armory__sheet {\n");
        $baseSlotsPos = strpos($armory, ".cms-armory__slots {\n");
        self::assertNotFalse($mediaPos);
        self::assertNotFalse($baseSheetPos);
        self::assertNotFalse($baseSlotsPos);
        self::assertGreaterThan($baseSheetPos, $mediaPos);
        self::assertGreaterThan($baseSlotsPos, $mediaPos);
        foreach ([
            '.cms-armory {',
            '.cms-armory__head {',
            '.cms-armory__tabs {',
            '.cms-armory__tabs .ui-button {',
            '.cms-armory__name {',
            '.cms-armory__sheet,',
            '.cms-armory__sheet--no-model {',
            '.cms-armory__slots,',
            '.cms-armory__slots--left {',
            '.cms-armory__slots--right {',
            '.cms-armory__slots--bottom {',
            '.cms-armory__model {',
            '.cms-armory__model-error {',
            '.cms-armory__stats {',
            '.cms-armory__stats-tabs {',
            '.cms-armory__trees {',
            '.cms-armory__achievement {',
            '.cms-armory__progress {',
        ] as $selector) {
            self::assertStringContainsString($selector, $mobile);
        }

        self::assertStringContainsString(
            ".cms-armory__sheet--no-model {\n"
            . "        grid-template-columns: 44px 44px;",
            $mobile
        );

        $narrow = $this->mediaBlock($armory, '359px');
        self::assertStringContainsString(
            '.cms-armory__sheet:not(.cms-armory__sheet--no-model) {',
            $narrow
        );
        self::assertStringContainsString("grid-template-columns: 44px minmax(0, 1fr) 44px;", $narrow);
        self::assertStringContainsString("grid-template-columns: 44px;", $narrow);
        self::assertStringNotContainsString('.cms-armory__sheet {', $narrow);

        foreach ([
            '.cms-armory {',
            '.cms-armory__head',
            '.cms-armory__tabs',
            '.cms-armory__name',
            '.cms-armory__sheet',
            '.cms-armory__slots',
            '.cms-armory__model',
            '.cms-armory__stats {',
            '.cms-armory__stats-tabs {',
            '.cms-armory__trees',
            '.cms-armory__achievement',
            '.cms-armory__progress',
        ] as $selector) {
            self::assertStringNotContainsString($selector, $responsive);
        }
    }

    private function mediaBlock(string $css, string $breakpoint): string
    {
        $pattern = '/@media \(max-width: ' . preg_quote($breakpoint, '/') . '\) \{\n(.*?)\n\}/s';
        self::assertSame(
            1,
            preg_match($pattern, $css, $matches),
            'Missing media query for max-width: ' . $breakpoint
        );

        return $matches[1];
    }

    private function publicFile(string $relativePath): string
    {
        $candidates = [
            dirname(__DIR__, 3) . '/public/' . $relativePath,
            dirname(__DIR__, 2) . '/public/' . $relativePath,
        ];

        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                return (string) file_get_contents($candidate);
            }
        }

        self::fail('Public file not found: ' . $relativePath);
    }
}
