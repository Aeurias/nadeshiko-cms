<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Wiring;

use Closure;

final class TrustedProxiesWiring
{
    /**
     * @param Closure(string): string $environmentValue
     * @return Closure(): list<string>
     */
    public static function provider(Closure $environmentValue): Closure
    {
        return static function () use ($environmentValue): array {
            $values = [];
            foreach (explode(',', $environmentValue('TRUSTED_PROXIES')) as $value) {
                $value = trim($value);
                if ($value !== '') {
                    $values[] = $value;
                }
            }

            return $values;
        };
    }
}
