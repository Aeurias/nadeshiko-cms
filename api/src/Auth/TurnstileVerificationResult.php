<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth;

/**
 * Outcome of one Turnstile siteverify call.
 *
 * Carries no token and no secret: error codes are Cloudflare's public
 * machine codes (or this service's fail-closed reasons), never the
 * values submitted.
 */
final readonly class TurnstileVerificationResult
{
    /**
     * @param list<string> $errorCodes
     */
    public function __construct(
        public bool $success,
        public ?string $hostname,
        public ?string $action,
        public array $errorCodes,
    ) {
    }

    /**
     * @param list<string> $errorCodes
     */
    public static function failure(
        array $errorCodes,
        ?string $hostname = null,
        ?string $action = null,
    ): self {
        return new self(false, $hostname, $action, $errorCodes);
    }

    public static function succeeded(?string $hostname, ?string $action): self
    {
        return new self(true, $hostname, $action, []);
    }
}
