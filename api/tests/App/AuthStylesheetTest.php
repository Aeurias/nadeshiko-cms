<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\Tests\Support\TemplatesDirectory;
use PHPUnit\Framework\TestCase;

final class AuthStylesheetTest extends TestCase
{
    public function testDarkActiveSubmitStyleIsDefinedOnce(): void
    {
        $css = $this->read('public/assets/css/auth.css');

        self::assertSame(
            1,
            substr_count($css, '[data-theme="dark"] .cms-auth-submit:active {'),
        );
    }

    private function read(string $relativePath): string
    {
        $root = dirname(TemplatesDirectory::path());
        $contents = file_get_contents($root . '/' . $relativePath);
        self::assertIsString($contents);

        return $contents;
    }
}
