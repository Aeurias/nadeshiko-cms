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
        self::assertStringNotContainsString('.cms-armory__sheet', $responsive);
        self::assertStringNotContainsString('.cms-armory__slots', $responsive);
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
