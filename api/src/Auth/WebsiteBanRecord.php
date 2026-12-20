<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use UnexpectedValueException;

/**
 * One stored website_bans row, as read from wow_cms.
 *
 * accountId is a plain copy of the game account id in acore_auth;
 * there is no cross-database foreign key. bannedBy is the acting
 * admin account id. A null expiresAt is a permanent ban.
 */
final readonly class WebsiteBanRecord
{
    public function __construct(
        public int $accountId,
        public ?string $reason,
        public int $bannedBy,
        public DateTimeImmutable $bannedAt,
        public ?DateTimeImmutable $expiresAt,
    ) {
        if ($this->accountId < 1) {
            throw new InvalidArgumentException('Ban account id must be positive.');
        }

        if ($this->bannedBy < 1) {
            throw new InvalidArgumentException('Ban operator id must be positive.');
        }

        if ($this->reason !== null && ($this->reason === '' || mb_strlen($this->reason, 'UTF-8') > 255)) {
            throw new InvalidArgumentException('Ban reason must be between 1 and 255 characters when set.');
        }
    }

    /**
     * A ban is active while it has no expiry, or while its expiry
     * is still after $now. A ban expiring exactly at $now is over.
     */
    public function isActiveAt(DateTimeImmutable $now): bool
    {
        return $this->expiresAt === null || $this->expiresAt > $now;
    }

    /**
     * Hydrate one record from an associative PDO row.
     *
     * The repository selects every column under its stored name:
     * account_id, reason, banned_by, banned_at and expires_at.
     * Datetimes are UTC 'Y-m-d H:i:s' strings. Integer values may
     * arrive as int or as a numeric string, depending on the PDO
     * driver settings.
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            accountId: self::rowInt($row, 'account_id'),
            reason: self::rowNullableString($row, 'reason'),
            bannedBy: self::rowInt($row, 'banned_by'),
            bannedAt: self::rowDateTime($row, 'banned_at'),
            expiresAt: self::rowNullableDateTime($row, 'expires_at'),
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function rowInt(array $row, string $key): int
    {
        $value = $row[$key] ?? null;
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }

        throw new UnexpectedValueException('Expected an integer value for website ban column ' . $key . '.');
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function rowNullableString(array $row, string $key): ?string
    {
        $value = $row[$key] ?? null;
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            return $value;
        }

        throw new UnexpectedValueException('Expected a string value for website ban column ' . $key . '.');
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function rowDateTime(array $row, string $key): DateTimeImmutable
    {
        $value = self::rowNullableString($row, $key);
        if ($value === null) {
            throw new UnexpectedValueException('Expected a datetime value for website ban column ' . $key . '.');
        }

        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function rowNullableDateTime(array $row, string $key): ?DateTimeImmutable
    {
        $value = self::rowNullableString($row, $key);

        return $value === null ? null : new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }
}
