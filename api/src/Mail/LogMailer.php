<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Mail;

use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;
use JsonException;

/**
 * DEVELOPMENT ONLY - never use this mailer in production.
 *
 * This bastard writes full mail bodies - live reset and
 * verification tokens included - to a local JSON log. Dead
 * secret-bearing, that file is. Treat it so. Construction refuses
 * APP_ENV=production unless someone explicitly overrides the
 * guard, and overriding it in production wiring should get the
 * diff rejected on sight. Production gets SMTP, or NullMailer failing loudly.
 */
final class LogMailer implements MailerInterface
{
    /**
     * @var Closure(): DateTimeImmutable
     */
    private readonly Closure $clock;

    /**
     * @param null|Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private readonly string $logFilePath,
        ?Closure $clock = null,
        bool $allowForAnyEnvironment = false,
    ) {
        if (trim($this->logFilePath) === '') {
            throw new InvalidArgumentException('Mail log file path must not be empty.');
        }

        if (!$allowForAnyEnvironment && strtolower(trim((string) getenv('APP_ENV'))) === 'production') {
            throw new InvalidArgumentException(
                'LogMailer must not be used when APP_ENV is production.',
            );
        }

        $this->clock = $clock ?? static fn (): DateTimeImmutable => new DateTimeImmutable();
    }

    /**
     * @throws MailDeliveryException When the log entry cannot be written.
     */
    public function send(OutgoingEmail $email): void
    {
        $record = [
            'timestamp' => ($this->clock)()->format(DateTimeInterface::ATOM),
            'to' => $email->to,
            'subject' => $email->subject,
            'reply_to' => $email->replyTo,
            'text_body' => $email->textBody,
            'html_body' => $email->htmlBody,
            'text_body_sha256' => hash('sha256', $email->textBody),
            'html_body_sha256' => $email->htmlBody === null ? null : hash('sha256', $email->htmlBody),
        ];

        try {
            $line = json_encode(
                $record,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            ) . "\n";
        } catch (JsonException $exception) {
            throw new MailDeliveryException('Failed to encode mail log entry.', previous: $exception);
        }

        $this->ensureParentDirectoryExists();

        if (is_dir($this->logFilePath)) {
            throw new MailDeliveryException('Failed to write mail log file.');
        }

        if (file_put_contents($this->logFilePath, $line, FILE_APPEND | LOCK_EX) === false) {
            throw new MailDeliveryException('Failed to write mail log file.');
        }
    }

    /**
     * @throws MailDeliveryException When the parent directory cannot be created.
     */
    private function ensureParentDirectoryExists(): void
    {
        $directory = dirname($this->logFilePath);
        if ($directory === '.' || is_dir($directory)) {
            return;
        }

        if (file_exists($directory)) {
            throw new MailDeliveryException('Failed to write mail log file.');
        }

        if (!mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new MailDeliveryException('Failed to write mail log file.');
        }
    }
}
