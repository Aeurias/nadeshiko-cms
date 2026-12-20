<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * One stored security event row, as the repository keeps it.
 *
 * accountId is null for a failure against an unknown username;
 * canonicalUsername then holds the lookup snapshot. For events
 * tied to a known account, accountId is the plain copy of
 * acore_auth.account.id and canonicalUsername may repeat it as
 * captured at the time. Either may be null when the caller had
 * nothing to record.
 *
 * Nullable strings are trimmed, empty becomes null, and every
 * value is capped at its column length in code points by
 * mb_substr, so a long user-agent can never split a multibyte
 * character or fail a strict-mode insert. No password, token,
 * salt, verifier, raw email address or geo coordinate is ever
 * carried here.
 */
final readonly class SecurityEventRecord
{
    private const CANONICAL_USERNAME_MAX_CODE_POINTS = 32;
    private const AUTH_METHOD_MAX_CODE_POINTS = 32;
    private const IP_ADDRESS_MAX_CODE_POINTS = 45;
    private const USER_AGENT_MAX_CODE_POINTS = 255;

    public ?string $canonicalUsername;
    public ?string $authMethod;
    public ?string $ipAddress;
    public ?string $userAgent;

    public function __construct(
        public int $id,
        public ?int $accountId,
        ?string $canonicalUsername,
        public SecurityEventType $eventType,
        ?string $authMethod,
        ?string $ipAddress,
        ?string $userAgent,
        public DateTimeImmutable $createdAt,
    ) {
        if ($this->id < 1) {
            throw new InvalidArgumentException('Security event id must be positive.');
        }

        if ($this->accountId !== null && $this->accountId < 1) {
            throw new InvalidArgumentException('Security event account id must be positive when set.');
        }

        $this->canonicalUsername = self::normaliseNullable(
            $canonicalUsername,
            self::CANONICAL_USERNAME_MAX_CODE_POINTS,
        );
        $this->authMethod = self::normaliseNullable(
            $authMethod,
            self::AUTH_METHOD_MAX_CODE_POINTS,
        );
        $this->ipAddress = self::normaliseNullable(
            $ipAddress,
            self::IP_ADDRESS_MAX_CODE_POINTS,
        );
        $this->userAgent = self::normaliseNullable(
            $userAgent,
            self::USER_AGENT_MAX_CODE_POINTS,
        );
    }

    private static function normaliseNullable(?string $value, int $maxCodePoints): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);
        if (!mb_check_encoding($trimmed, 'UTF-8')) {
            return null;
        }

        $normalised = mb_substr($trimmed, 0, $maxCodePoints, 'UTF-8');

        return $normalised === '' ? null : $normalised;
    }
}
