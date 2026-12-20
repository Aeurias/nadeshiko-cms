<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http\Support;

use App\Auth\TurnstileVerifierInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Turnstile gate for the auth handlers.
 *
 * Extracts the Turnstile token from the form values and verifies
 * it server-side. The remote IP comes from the server params
 * only, and the verifier fails closed on every error.
 */
final class TurnstileGate
{
    public function __construct(
        private readonly TurnstileVerifierInterface $turnstile,
    ) {
    }

    /**
     * @param array<string, mixed> $values
     */
    public function turnstilePassed(
        ServerRequestInterface $request,
        array $values,
        ?string $expectedAction = null,
        ?string $remoteIp = null,
    ): bool {
        $token = FormValues::stringValue($values, 'cf-turnstile-response');
        if ($token === '') {
            $token = FormValues::stringValue($values, 'turnstile_token');
        }

        if ($remoteIp === null) {
            $serverRemoteIp = $request->getServerParams()['REMOTE_ADDR'] ?? null;
            $remoteIp = is_string($serverRemoteIp) ? $serverRemoteIp : null;
        }

        $result = $this->turnstile->verify($token, $remoteIp !== '' ? $remoteIp : null, $expectedAction);

        return $result->success;
    }
}
