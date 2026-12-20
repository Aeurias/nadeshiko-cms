<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth;

/**
 * Raw registration material for one password.
 *
 * The verifier is password-equivalent in context: it lets anyone who also
 * holds the username and salt test password guesses offline. Never log it,
 * never put it in a session or DTO that leaves the registration request,
 * and hand it straight to account persistence by binary binding.
 */
final readonly class Srp6RegistrationData
{
    public function __construct(
        public string $salt,
        public string $verifier,
    ) {
    }
}
