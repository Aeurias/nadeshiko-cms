<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Mail;

/**
 * This bastard sends fuck all and says so: callers get MailDeliveryException.
 * A forced password reset must fail before touching the target's sessions.
 */
final class NullMailer implements MailerInterface
{
    public function send(OutgoingEmail $email): void
    {
        throw new MailDeliveryException('Mail transport is not configured.');
    }
}
