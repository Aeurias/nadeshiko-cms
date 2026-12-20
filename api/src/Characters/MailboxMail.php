<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Characters;

/**
 * One returnable mail of a character, as read from
 * acore_characters.mail.
 *
 * id is the mail row id the `.mail return` command takes;
 * senderName is the sending character's name (empty for non-player
 * senders); attachmentCount counts mail_items rows; money is the
 * copper attached; deliveredAt is the delivery timestamp.
 */
final readonly class MailboxMail
{
    public function __construct(
        public int $id,
        public string $senderName,
        public string $subject,
        public int $money,
        public int $attachmentCount,
        public \DateTimeImmutable $deliveredAt,
    ) {
    }
}
