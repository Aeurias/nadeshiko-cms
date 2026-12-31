<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Mail;

/**
 * Reports delivery failure when mail is not configured.
 */
final class NullMailer implements MailerInterface
{
    public function send(OutgoingEmail $email): void
    {
        throw new MailDeliveryException('Mail transport is not configured.');
    }
}
