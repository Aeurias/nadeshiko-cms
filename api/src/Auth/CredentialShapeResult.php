<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth;

final readonly class CredentialShapeResult
{
    /**
     * @param list<CredentialShapeViolation> $violations
     */
    public function __construct(
        public array $violations,
    ) {
    }

    public function isValid(): bool
    {
        return $this->violations === [];
    }

    public function has(CredentialShapeViolation $violation): bool
    {
        return in_array($violation, $this->violations, true);
    }
}
