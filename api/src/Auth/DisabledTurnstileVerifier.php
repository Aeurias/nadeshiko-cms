<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth;

/**
 * Turnstile verifier used when no secret key is configured.
 *
 * CAPTCHA is optional: a deployment that has configured no Turnstile
 * secret has nothing to verify a token against, so this verifier
 * accepts every submission instead of failing every sign-in. As soon
 * as a secret is stored, TurnstileWiring switches back to the real
 * HTTP verifier, which fails closed on every error.
 */
final class DisabledTurnstileVerifier implements TurnstileVerifierInterface
{
    public function verify(
        string $token,
        ?string $remoteIp = null,
        ?string $expectedAction = null,
        ?string $idempotencyKey = null,
    ): TurnstileVerificationResult {
        return TurnstileVerificationResult::succeeded(null, $expectedAction);
    }
}
