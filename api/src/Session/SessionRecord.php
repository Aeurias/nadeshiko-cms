<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Session;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * One stored server-side session row, as the repository keeps it.
 *
 * Only hashes are stored: tokenHash is the SHA-256 of the opaque cookie
 * value and csrfTokenHash is the SHA-256 of the CSRF token. The raw
 * values exist only in the browser and in the request that minted them.
 * A session is valid strictly before both expiry instants.
 */
final readonly class SessionRecord
{
    public function __construct(
        public string $tokenHash,
        public int $accountId,
        public string $authMethod,
        public ?string $csrfTokenHash,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $lastActivityAt,
        public DateTimeImmutable $idleExpiresAt,
        public DateTimeImmutable $absoluteExpiresAt,
        public ?DateTimeImmutable $stepUpAt = null,
        public ?string $ipAddress = null,
        public ?string $userAgent = null,
        public bool $claimRestricted = false,
    ) {
        self::assertValidTokenHash($this->tokenHash);
        self::assertPositiveAccountId($this->accountId);
        self::assertNonEmptyAuthMethod($this->authMethod);
    }

    private static function assertValidTokenHash(string $tokenHash): void
    {
        if (strlen($tokenHash) !== 64 || !ctype_xdigit($tokenHash)) {
            throw new InvalidArgumentException('Session token hash must be 64 hex characters.');
        }
    }

    private static function assertPositiveAccountId(int $accountId): void
    {
        if ($accountId < 1) {
            throw new InvalidArgumentException('Session account id must be positive.');
        }
    }

    private static function assertNonEmptyAuthMethod(string $authMethod): void
    {
        if ($authMethod === '') {
            throw new InvalidArgumentException('Session auth method must not be empty.');
        }
    }

    public function isExpiredAt(DateTimeImmutable $now): bool
    {
        return $now >= $this->idleExpiresAt || $now >= $this->absoluteExpiresAt;
    }

    public function withActivity(
        DateTimeImmutable $lastActivityAt,
        DateTimeImmutable $idleExpiresAt,
    ): self {
        return new self(
            tokenHash: $this->tokenHash,
            accountId: $this->accountId,
            authMethod: $this->authMethod,
            csrfTokenHash: $this->csrfTokenHash,
            createdAt: $this->createdAt,
            lastActivityAt: $lastActivityAt,
            idleExpiresAt: $idleExpiresAt,
            absoluteExpiresAt: $this->absoluteExpiresAt,
            stepUpAt: $this->stepUpAt,
            ipAddress: $this->ipAddress,
            userAgent: $this->userAgent,
            claimRestricted: $this->claimRestricted,
        );
    }

    public function withCsrfTokenHash(string $csrfTokenHash): self
    {
        return new self(
            tokenHash: $this->tokenHash,
            accountId: $this->accountId,
            authMethod: $this->authMethod,
            csrfTokenHash: $csrfTokenHash,
            createdAt: $this->createdAt,
            lastActivityAt: $this->lastActivityAt,
            idleExpiresAt: $this->idleExpiresAt,
            absoluteExpiresAt: $this->absoluteExpiresAt,
            stepUpAt: $this->stepUpAt,
            ipAddress: $this->ipAddress,
            userAgent: $this->userAgent,
            claimRestricted: $this->claimRestricted,
        );
    }

    public function withStepUpAt(DateTimeImmutable $stepUpAt): self
    {
        return new self(
            tokenHash: $this->tokenHash,
            accountId: $this->accountId,
            authMethod: $this->authMethod,
            csrfTokenHash: $this->csrfTokenHash,
            createdAt: $this->createdAt,
            lastActivityAt: $this->lastActivityAt,
            idleExpiresAt: $this->idleExpiresAt,
            absoluteExpiresAt: $this->absoluteExpiresAt,
            stepUpAt: $stepUpAt,
            ipAddress: $this->ipAddress,
            userAgent: $this->userAgent,
            claimRestricted: $this->claimRestricted,
        );
    }

    public function withClaimRestricted(bool $claimRestricted): self
    {
        return new self(
            tokenHash: $this->tokenHash,
            accountId: $this->accountId,
            authMethod: $this->authMethod,
            csrfTokenHash: $this->csrfTokenHash,
            createdAt: $this->createdAt,
            lastActivityAt: $this->lastActivityAt,
            idleExpiresAt: $this->idleExpiresAt,
            absoluteExpiresAt: $this->absoluteExpiresAt,
            stepUpAt: $this->stepUpAt,
            ipAddress: $this->ipAddress,
            userAgent: $this->userAgent,
            claimRestricted: $claimRestricted,
        );
    }
}
