<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth;

use InvalidArgumentException;

/**
 * One stored game account credential row, as read from acore_auth.
 *
 * Salt and verifier are raw 32-byte strings exactly as stored in
 * binary(32) columns. The verifier is password-equivalent in context:
 * never log it, never serialise it into a response or audit entry, and
 * compare against it only through Srp6Verifier::verify().
 */
final readonly class GameAccountRecord
{
    public function __construct(
        public int $id,
        public string $username,
        public string $salt,
        public string $verifier,
    ) {
        if ($this->id < 1) {
            throw new InvalidArgumentException('Account id must be positive.');
        }

        if ($this->username === '') {
            throw new InvalidArgumentException('Account username must not be empty.');
        }

        if (strlen($this->salt) !== Srp6Verifier::SALT_LENGTH) {
            throw new InvalidArgumentException('Salt must be 32 raw bytes.');
        }

        if (strlen($this->verifier) !== Srp6Verifier::VERIFIER_LENGTH) {
            throw new InvalidArgumentException('Verifier must be 32 raw bytes.');
        }
    }
}
