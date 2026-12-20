<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth\Passkey;

use RuntimeException;
use Throwable;

/**
 * The only failure a passkey ceremony reports to its caller.
 *
 * Every rejection path in PasskeyService (malformed payload,
 * unknown or expired challenge, library verification failure,
 * duplicate credential, unknown credential) lands here with
 * one fixed message. The specific cause stays in the chained
 * previous exception for server-side logging, so handlers can
 * never leak ceremony internals to the browser: the response
 * is the same sentence for a mistyped payload and for a bad
 * signature.
 */
final class PasskeyVerificationException extends RuntimeException
{
    public const string MESSAGE = 'Passkey verification failed.';

    public function __construct(?Throwable $previous = null)
    {
        parent::__construct(self::MESSAGE, 0, $previous);
    }
}
