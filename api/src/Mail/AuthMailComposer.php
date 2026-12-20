<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Mail;

/**
 * Builds the account mails (verification and password reset) with a
 * plain-text body and a themed HTML body from the same link.
 *
 * Both bodies carry the same URL, so a client without HTML still
 * gets a complete message.
 */
final readonly class AuthMailComposer
{
    public function __construct(
        private EmailTokenLinkFactory $links,
        private MailTheme $theme,
    ) {
    }

    public function verification(string $to, string $rawToken): OutgoingEmail
    {
        return $this->compose(
            $to,
            'Verify your email address',
            'Verify your email address',
            'Open the button below to confirm this address and unlock your account tools.',
            'Verify email address',
            $this->links->verifyEmailUrl($rawToken),
        );
    }

    public function passwordReset(string $to, string $rawToken): OutgoingEmail
    {
        return $this->compose(
            $to,
            'Reset your password',
            'Reset your password',
            'Open the button below to choose a new password. If you did not ask for this, you can ignore this email.',
            'Choose a new password',
            $this->links->passwordResetUrl($rawToken),
        );
    }

    private function compose(
        string $to,
        string $subject,
        string $heading,
        string $explanation,
        string $label,
        string $url,
    ): OutgoingEmail {
        $body = $this->theme->heading($heading)
            . $this->theme->paragraph($explanation)
            . $this->theme->action($label, $url)
            . $this->theme->subcopy($label, $url);

        return new OutgoingEmail(
            to: $to,
            subject: $subject,
            textBody: $heading . "\n\n" . $explanation . "\n\n" . $url
                . ($this->theme->branding()->privacyUrl === ''
                    ? ''
                    : "\n\nPrivacy: " . $this->theme->branding()->privacyUrl),
            htmlBody: $this->theme->layout($body),
        );
    }
}
