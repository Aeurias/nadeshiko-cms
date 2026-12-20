<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Auth\TurnstileVerificationResult;
use App\Auth\TurnstileVerifierInterface;

/**
 * Fail-closed Turnstile verifier for zero-argument wiring.
 *
 * Verification always fails, so no POST passes the Turnstile gate
 * until real wiring supplies a live verifier.
 */
final class FailClosedTurnstileVerifier implements TurnstileVerifierInterface
{
    public function verify(
        string $token,
        ?string $remoteIp = null,
        ?string $expectedAction = null,
        ?string $idempotencyKey = null,
    ): TurnstileVerificationResult {
        return TurnstileVerificationResult::failure(['verification_unavailable']);
    }
}
