<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Mail;

/**
 * Discards every message silently.
 *
 * This is the production-safe default when mail is not configured:
 * handlers can depend on MailerInterface unconditionally, and an
 * unconfigured deployment sends nothing instead of failing loudly
 * or pretending a message went out.
 */
final class NullMailer implements MailerInterface
{
    public function send(OutgoingEmail $email): void
    {
    }
}
