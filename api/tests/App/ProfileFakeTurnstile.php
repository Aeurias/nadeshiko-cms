<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\Auth\TurnstileVerificationResult;
use App\Auth\TurnstileVerifierInterface;

/**
 * Minimal always-pass Turnstile fake for profile handler tests.
 */
final class ProfileFakeTurnstile implements TurnstileVerifierInterface
{
    public function verify(
        string $token,
        ?string $remoteIp = null,
        ?string $expectedAction = null,
        ?string $idempotencyKey = null,
    ): TurnstileVerificationResult {
        return TurnstileVerificationResult::succeeded('example.com', null);
    }
}
