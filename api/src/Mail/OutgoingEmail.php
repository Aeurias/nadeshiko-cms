<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Mail;

use InvalidArgumentException;

/**
 * One email to send: a plain-text body always, HTML optionally.
 *
 * Values are stored as given. Validation rejects empty or
 * whitespace-only fields, malformed addresses, and line breaks in
 * header fields (recipient, subject, reply-to), so a later SMTP
 * transport cannot be used for header injection. Exception
 * messages name the field only: they never quote the submitted
 * address, subject, or bodies, which may carry live tokens.
 */
final readonly class OutgoingEmail
{
    public function __construct(
        public string $to,
        public string $subject,
        public string $textBody,
        public ?string $htmlBody = null,
        public ?string $replyTo = null,
    ) {
        self::requireAddress($this->to, 'Recipient address');
        self::requireHeaderText($this->subject, 'Subject');
        self::requireText($this->textBody, 'Text body');

        if ($this->htmlBody !== null) {
            self::requireText($this->htmlBody, 'HTML body');
        }

        if ($this->replyTo !== null) {
            self::requireAddress($this->replyTo, 'Reply-To address');
        }
    }

    private static function requireAddress(string $address, string $label): void
    {
        if (trim($address) === '') {
            throw new InvalidArgumentException($label . ' must not be empty.');
        }

        if (self::containsLineBreak($address) || filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException($label . ' is invalid.');
        }
    }

    private static function requireHeaderText(string $value, string $label): void
    {
        self::requireText($value, $label);

        if (self::containsLineBreak($value)) {
            throw new InvalidArgumentException($label . ' must not contain line breaks.');
        }
    }

    private static function requireText(string $value, string $label): void
    {
        if (trim($value) === '') {
            throw new InvalidArgumentException($label . ' must not be empty.');
        }
    }

    private static function containsLineBreak(string $value): bool
    {
        return str_contains($value, "\r") || str_contains($value, "\n");
    }
}
