<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth;

/**
 * The kind of security event stored in security_events.
 *
 * Values mirror the event_type column in
 * database/005_security_events.sql exactly. This is a closed
 * enum on purpose: add a case deliberately, with its migration
 * note, rather than recording free-form event names. The
 * sign-in method (auth_method) stays free-form instead, so
 * 'passkey' or 'oauth:google' need no new case.
 */
enum SecurityEventType: string
{
    case LoginSuccess = 'login_success';
    case LoginFailure = 'login_failure';
    case Logout = 'logout';
    case PasswordChanged = 'password_changed';
    case PasswordResetCompleted = 'password_reset_completed';
    case EmailChanged = 'email_changed';
    case EmailVerificationCompleted = 'email_verification_completed';
    case SessionRevoked = 'session_revoked';
    case PasskeyRegistered = 'passkey_registered';
    case OauthLinked = 'oauth_linked';
    case OauthUnlinked = 'oauth_unlinked';
    case AdminGranted = 'admin_granted';
    case AdminRevoked = 'admin_revoked';
}
