<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use Closure;
use Throwable;

/**
 * Resolves a canonical username to its stored, valid email address.
 *
 * The address always comes from stored account state, never from the
 * request. A missing lookup, a lookup failure or an invalid address
 * resolves to an empty string, so callers send no mail.
 */
final class StoredEmailResolver
{
    /**
     * @param null|Closure(string): ?string $storedEmailLookup
     */
    public function __construct(
        private readonly ?Closure $storedEmailLookup,
    ) {
    }

    public function resolve(string $canonicalUsername): string
    {
        if ($this->storedEmailLookup === null) {
            return '';
        }

        try {
            $stored = ($this->storedEmailLookup)($canonicalUsername);
        } catch (Throwable) {
            return '';
        }

        if ($stored === null) {
            return '';
        }

        $stored = trim($stored);

        return filter_var($stored, FILTER_VALIDATE_EMAIL) === false ? '' : $stored;
    }
}
