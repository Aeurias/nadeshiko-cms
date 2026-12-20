<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth;

use Closure;
use DateInterval;
use DateTimeImmutable;

/**
 * Opaque single-use tokens for password reset and email verification.
 *
 * Pure functions plus value objects: this service makes no database
 * calls. Callers persist IssuedToken::$tokenHash (SHA-256 of the raw
 * token) and check a presented token with matches() and isExpired().
 * Recovery and verification tokens are therefore hashed and expiring at
 * rest; a database leak does not hand out usable links.
 *
 * Lifetimes: password reset 30 minutes, email verification 24 hours
 * (see TokenPurpose). A token is valid strictly before its expiry
 * instant and expired at that instant.
 */
final class TokenService
{
    /**
     * @var Closure(): DateTimeImmutable
     */
    private readonly Closure $clock;

    /**
     * @param null|Closure(): DateTimeImmutable $clock
     */
    public function __construct(?Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): DateTimeImmutable => new DateTimeImmutable();
    }

    public function generate(TokenPurpose $purpose): IssuedToken
    {
        $rawToken = $this->generateRawToken();
        $issuedAt = $this->now();

        return new IssuedToken(
            rawToken: $rawToken,
            tokenHash: $this->hash($rawToken),
            purpose: $purpose,
            issuedAt: $issuedAt,
            expiresAt: $this->expiresAt($purpose, $issuedAt),
        );
    }

    public function generateRawToken(): string
    {
        return self::base64UrlEncode(random_bytes(32));
    }

    public function hash(string $rawToken): string
    {
        return hash('sha256', $rawToken);
    }

    public function matches(string $rawToken, string $expectedTokenHash): bool
    {
        return hash_equals($expectedTokenHash, $this->hash($rawToken));
    }

    public function verify(
        string $rawToken,
        string $expectedTokenHash,
        DateTimeImmutable $expiresAt,
        ?DateTimeImmutable $now = null,
    ): bool {
        if ($this->isExpired($expiresAt, $now)) {
            return false;
        }

        return $this->matches($rawToken, $expectedTokenHash);
    }

    public function isExpired(DateTimeImmutable $expiresAt, ?DateTimeImmutable $now = null): bool
    {
        return ($now ?? $this->now()) >= $expiresAt;
    }

    public function expiresAt(TokenPurpose $purpose, ?DateTimeImmutable $issuedAt = null): DateTimeImmutable
    {
        return self::addSeconds($issuedAt ?? $this->now(), $purpose->ttlSeconds());
    }

    public function ttlSeconds(TokenPurpose $purpose): int
    {
        return $purpose->ttlSeconds();
    }

    public function now(): DateTimeImmutable
    {
        return ($this->clock)();
    }

    public static function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function addSeconds(DateTimeImmutable $from, int $seconds): DateTimeImmutable
    {
        return $from->add(new DateInterval('PT' . $seconds . 'S'));
    }
}
