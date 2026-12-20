<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Support;

use RuntimeException;

/**
 * Locates the repository's Twig templates from any test support class.
 *
 * Walks up from this file until a directory holds
 * templates/layout/base.twig, so the tests do not depend on a
 * development mount at /app/templates or on the stub api/templates
 * directory that only carries a .gitkeep.
 */
final class TemplatesDirectory
{
    public static function path(): string
    {
        $directory = __DIR__;
        while (true) {
            $candidate = $directory . '/templates';
            if (is_file($candidate . '/layout/base.twig')) {
                return $candidate;
            }

            $parent = dirname($directory);
            if ($parent === $directory) {
                throw new RuntimeException('The templates directory could not be located.');
            }
            $directory = $parent;
        }
    }
}
