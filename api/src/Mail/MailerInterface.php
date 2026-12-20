<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Mail;

/**
 * Sends one outgoing email.
 *
 * Implementations must throw MailDeliveryException on any failure
 * and must never return normally for a message they did not send.
 * The SMTP implementation lands later; NullMailer and LogMailer
 * cover the unconfigured and local-development cases.
 */
interface MailerInterface
{
    /**
     * @throws MailDeliveryException When the message is not sent.
     */
    public function send(OutgoingEmail $email): void;
}
