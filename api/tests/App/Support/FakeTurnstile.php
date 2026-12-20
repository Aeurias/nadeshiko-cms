<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App\Support;

use App\Auth\TurnstileVerificationResult;
use App\Auth\TurnstileVerifierInterface;

final class FakeTurnstile implements TurnstileVerifierInterface
{
    public int $calls = 0;

    public ?string $lastExpectedAction = null;

    public function __construct(
        private readonly bool $success,
    ) {
    }

    public function verify(
        string $token,
        ?string $remoteIp = null,
        ?string $expectedAction = null,
        ?string $idempotencyKey = null,
    ): TurnstileVerificationResult {
        $this->calls++;
        $this->lastExpectedAction = $expectedAction;

        return $this->success
            ? TurnstileVerificationResult::succeeded('example.com', null)
            : TurnstileVerificationResult::failure(['invalid_token']);
    }
}
