<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth\Passkey;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * One stored passkey_credentials row, as read from wow_cms.
 *
 * credentialId and publicKeyCose are raw bytes, never
 * base64: the library hands them over as binary strings and
 * the database columns are VARBINARY/MEDIUMBLOB, so no
 * encoding layer sits between storage and verification.
 * transports is the comma-separated column parsed back to a
 * list; an empty list means the client reported none. name
 * is the user-chosen label and stays null until the user
 * renames the credential. lastUsedAt stays null until the
 * first successful passkey sign-in. Datetimes are UTC.
 */
final readonly class PasskeyCredentialRecord
{
    /**
     * @param list<string> $transports
     */
    public function __construct(
        public int $id,
        public int $accountId,
        public string $credentialId,
        public string $publicKeyCose,
        public int $signCount,
        public array $transports,
        public ?string $name,
        public DateTimeImmutable $createdAt,
        public ?DateTimeImmutable $lastUsedAt,
    ) {
        if ($this->id < 1) {
            throw new InvalidArgumentException('Passkey credential id must be positive.');
        }

        if ($this->accountId < 1) {
            throw new InvalidArgumentException('Passkey credential account id must be positive.');
        }

        if ($this->credentialId === '') {
            throw new InvalidArgumentException('Passkey credential id bytes must not be empty.');
        }

        if ($this->publicKeyCose === '') {
            throw new InvalidArgumentException('Passkey credential public key must not be empty.');
        }

        if ($this->signCount < 0) {
            throw new InvalidArgumentException('Passkey credential sign count must not be negative.');
        }
    }
}
