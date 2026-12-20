<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Wiring;

use App\Auth\DisabledTurnstileVerifier;
use App\Auth\HttpTurnstileVerifier;
use App\Auth\TurnstileVerifierInterface;

final class TurnstileWiring
{
    public static function create(SettingsValues $settings): TurnstileVerifierInterface
    {
        $secret = static fn (): string => $settings->secret('TURNSTILE_SECRET_KEY', 'turnstile.secret_key');

        // No secret configured means CAPTCHA is off: accept, and log
        // the real verifier's reasons once a secret exists so a failed
        // challenge can be diagnosed (hostname, action or token).
        if (trim($secret()) === '') {
            return new DisabledTurnstileVerifier();
        }

        return new HttpTurnstileVerifier(
            $secret,
            HttpTurnstileVerifier::streamTransport(),
            $settings->storedThenEnvironment('turnstile.expected_hostname', 'TURNSTILE_EXPECTED_HOSTNAME'),
        );
    }
}
