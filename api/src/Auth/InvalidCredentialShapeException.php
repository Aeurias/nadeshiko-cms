<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth;

use InvalidArgumentException;

final class InvalidCredentialShapeException extends InvalidArgumentException
{
    public function __construct(
        public readonly CredentialShapeResult $result,
    ) {
        $codes = array_map(
            static fn (CredentialShapeViolation $violation): string => $violation->value,
            $result->violations,
        );

        parent::__construct('Credential shape is invalid: ' . implode(',', $codes));
    }
}
