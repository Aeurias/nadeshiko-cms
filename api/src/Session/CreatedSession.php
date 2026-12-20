<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Session;

/**
 * A freshly minted session: the raw token and raw CSRF token are shown
 * to the browser once, here, and never stored. Only their SHA-256
 * hashes on the record reach persistence.
 */
final readonly class CreatedSession
{
    public function __construct(
        public string $rawToken,
        public SessionRecord $record,
        public string $rawCsrfToken,
    ) {
    }
}
