<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth;

/**
 * Server-side Cloudflare Turnstile verification.
 *
 * Implementations fail closed: every error, including a transport
 * failure, is a failed verification. Tokens are verified server-side
 * only and are never stored or logged by an implementation.
 */
interface TurnstileVerifierInterface
{
    public function verify(
        string $token,
        ?string $remoteIp = null,
        ?string $expectedAction = null,
        ?string $idempotencyKey = null,
    ): TurnstileVerificationResult;
}
