<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth;

enum TokenPurpose: string
{
    case PasswordReset = 'password_reset';
    case EmailVerification = 'email_verification';

    public function ttlSeconds(): int
    {
        return match ($this) {
            self::PasswordReset => 30 * 60,
            self::EmailVerification => 24 * 60 * 60,
        };
    }
}
