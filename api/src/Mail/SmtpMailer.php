<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Mail;

use Closure;
use InvalidArgumentException;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * Sends mail through a real Symfony SMTP transport.
 *
 * Transport failures become a MailDeliveryException with one fixed
 * message: server replies can quote addresses and other sensitive
 * text, so the original exception is deliberately not chained.
 * Validation messages likewise name the field only and never quote
 * the submitted from address or from name.
 */
final class SmtpMailer implements MailerInterface
{
    private readonly string $fromAddress;

    private readonly ?string $fromName;

    public function __construct(
        private readonly TransportInterface $transport,
        string $fromAddress,
        ?string $fromName = null,
    ) {
        $fromAddress = trim($fromAddress);
        if (filter_var($fromAddress, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('From address is invalid.');
        }
        $this->fromAddress = $fromAddress;

        $fromName = $fromName === null ? null : trim($fromName);
        if ($fromName === '') {
            $fromName = null;
        }
        if (
            $fromName !== null
            && (str_contains($fromName, "\r") || str_contains($fromName, "\n"))
        ) {
            throw new InvalidArgumentException('From name must not contain line breaks.');
        }
        $this->fromName = $fromName;
    }

    /**
     * @throws MailDeliveryException When the message is not sent.
     */
    public function send(OutgoingEmail $email): void
    {
        $message = (new Email())
            ->from(new Address($this->fromAddress, $this->fromName ?? ''))
            ->to(new Address($email->to))
            ->subject($email->subject)
            ->text($email->textBody);

        if ($email->htmlBody !== null) {
            $message->html($email->htmlBody);
        }

        // Answering a no-reply notice should reach someone, so the
        // From address is the default Reply-To unless one is given.
        $message->replyTo(new Address($email->replyTo ?? $this->fromAddress));

        try {
            $this->transport->send($message);
        } catch (Throwable) {
            throw new MailDeliveryException('SMTP delivery failed.');
        }
    }

    /**
     * Builds the Symfony mailer DSN for one SMTP server.
     *
     * Encryption 'ssl' uses the smtps scheme, 'tls' uses smtp with
     * require_tls so a server without STARTTLS fails instead of
     * sending credentials in plaintext, and 'none' uses plain smtp
     * with no TLS option. Userinfo is omitted entirely when the
     * username is empty, even if a password was supplied.
     */
    public static function buildDsn(
        string $host,
        int $port,
        string $encryption,
        string $username,
        string $password,
    ): string {
        $normalizedEncryption = strtolower(trim($encryption));
        $scheme = match ($normalizedEncryption) {
            'ssl' => 'smtps',
            'tls', 'none' => 'smtp',
            default => throw new InvalidArgumentException('SMTP encryption is invalid.'),
        };

        $userinfo = '';
        if ($username !== '') {
            $userinfo = urlencode($username);
            if ($password !== '') {
                $userinfo .= ':' . urlencode($password);
            }
            $userinfo .= '@';
        }

        $options = ['timeout' => '15'];
        if ($normalizedEncryption === 'tls') {
            $options['require_tls'] = '1';
        }

        return $scheme . '://' . $userinfo . trim($host) . ':' . $port
            . '?' . http_build_query($options);
    }

    /**
     * Builds a mailer from environment values.
     *
     * The port defaults by encryption when MAIL_SMTP_PORT is empty:
     * 587 for tls, 465 for ssl, and 25 for none. MAIL_FROM_ADDRESS
     * defaults to hello@example.com when empty.
     *
     * @param Closure(string): string $env
     */
    public static function fromConfig(Closure $env): self
    {
        $host = trim($env('MAIL_SMTP_HOST'));
        if ($host === '') {
            throw new InvalidArgumentException('SMTP host must not be empty.');
        }

        $encryption = strtolower(trim($env('MAIL_SMTP_ENCRYPTION')));
        if ($encryption === '') {
            $encryption = 'tls';
        }

        $portValue = trim($env('MAIL_SMTP_PORT'));
        if ($portValue === '') {
            $port = match ($encryption) {
                'tls' => 587,
                'ssl' => 465,
                'none' => 25,
                default => throw new InvalidArgumentException('SMTP encryption is invalid.'),
            };
        } else {
            $port = filter_var($portValue, FILTER_VALIDATE_INT);
            if ($port === false || $port < 1 || $port > 65535) {
                throw new InvalidArgumentException('SMTP port is invalid.');
            }
        }

        $fromAddress = trim($env('MAIL_FROM_ADDRESS'));
        if ($fromAddress === '') {
            $fromAddress = 'hello@example.com';
        }

        $fromName = trim($env('MAIL_FROM_NAME'));

        return new self(
            Transport::fromDsn(self::buildDsn(
                $host,
                $port,
                $encryption,
                trim($env('MAIL_SMTP_USERNAME')),
                $env('MAIL_SMTP_PASSWORD'),
            )),
            $fromAddress,
            $fromName === '' ? null : $fromName,
        );
    }

    /**
     * Build from a full mailer DSN (for example sendmail://default),
     * taking only the sender identity from the environment.
     *
     * @param Closure(string): string $env
     */
    public static function fromDsn(string $dsn, Closure $env): self
    {
        $fromAddress = trim($env('MAIL_FROM_ADDRESS'));
        if ($fromAddress === '') {
            $fromAddress = 'hello@example.com';
        }

        $fromName = trim($env('MAIL_FROM_NAME'));

        return new self(
            Transport::fromDsn($dsn),
            $fromAddress,
            $fromName === '' ? null : $fromName,
        );
    }
}
