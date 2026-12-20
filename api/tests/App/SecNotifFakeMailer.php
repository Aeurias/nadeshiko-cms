<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\Mail\MailDeliveryException;
use App\Mail\MailerInterface;
use App\Mail\OutgoingEmail;

/**
 * Recording mailer fake for notification tests.
 */
final class SecNotifFakeMailer implements MailerInterface
{
    /** @var list<OutgoingEmail> */
    public array $sent = [];

    public bool $throwsOnSend = false;

    public function send(OutgoingEmail $email): void
    {
        if ($this->throwsOnSend) {
            throw new MailDeliveryException('Fake mail delivery failed.');
        }

        $this->sent[] = $email;
    }
}
