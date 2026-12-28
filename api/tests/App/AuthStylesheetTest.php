<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use PHPUnit\Framework\TestCase;

final class AuthStylesheetTest extends TestCase
{
    public function testDarkActiveSubmitStyleIsDefinedOnce(): void
    {
        $path = dirname(__DIR__, 2) . '/public/assets/css/auth.css';
        $css = file_get_contents($path);
        self::assertIsString($css);

        self::assertSame(
            1,
            substr_count($css, '[data-theme="dark"] .cms-auth-submit:active {'),
        );
    }
}
