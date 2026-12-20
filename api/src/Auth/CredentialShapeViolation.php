<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth;

enum CredentialShapeViolation: string
{
    case UsernameEmpty = 'username_empty';
    case UsernameTooLong = 'username_too_long';
    case UsernameInvalidUtf8 = 'username_invalid_utf8';
    case PasswordEmpty = 'password_empty';
    case PasswordTooLong = 'password_too_long';
    case PasswordInvalidUtf8 = 'password_invalid_utf8';
    case PasswordTooShort = 'password_too_short';
    case UsernameForbiddenCharacter = 'username_forbidden_character';
    case PasswordForbiddenCharacter = 'password_forbidden_character';
    case PasswordBreached = 'password_breached';
}
