<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth;

use App\Auth\TokenPurpose;
use App\Auth\TokenService;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class TokenServiceTest extends TestCase
{
    private function serviceAt(DateTimeImmutable $now): TokenService
    {
        return new TokenService(static fn (): DateTimeImmutable => $now);
    }

    private function fixedNow(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-15T12:00:00+00:00');
    }

    public function testGenerateReturnsBase64UrlTokenOf32RandomBytes(): void
    {
        $issued = $this->serviceAt($this->fixedNow())->generate(TokenPurpose::PasswordReset);

        self::assertSame(43, strlen($issued->rawToken));
        self::assertDoesNotMatchRegularExpression('/[^A-Za-z0-9_-]/', $issued->rawToken);
        self::assertSame(32, strlen(self::decodeBase64Url($issued->rawToken)));
    }

    public function testGeneratedTokensAreUnique(): void
    {
        $service = $this->serviceAt($this->fixedNow());

        self::assertNotSame(
            $service->generate(TokenPurpose::PasswordReset)->rawToken,
            $service->generate(TokenPurpose::PasswordReset)->rawToken,
        );
    }

    public function testHashIsSha256HexOfRawToken(): void
    {
        $service = $this->serviceAt($this->fixedNow());
        $issued = $service->generate(TokenPurpose::EmailVerification);

        self::assertSame(hash('sha256', $issued->rawToken), $issued->tokenHash);
        self::assertSame(64, strlen($issued->tokenHash));
        self::assertSame(hash('sha256', 'known-token'), $service->hash('known-token'));
    }

    public function testMatchesUsesStoredHash(): void
    {
        $service = $this->serviceAt($this->fixedNow());
        $issued = $service->generate(TokenPurpose::PasswordReset);

        self::assertTrue($service->matches($issued->rawToken, $issued->tokenHash));
        self::assertFalse($service->matches($issued->rawToken . 'x', $issued->tokenHash));
        self::assertFalse($service->matches($issued->rawToken, $service->hash('other-token')));
        self::assertFalse($service->matches($issued->rawToken, 'short'));
    }

    public function testPasswordResetExpiresAfterThirtyMinutes(): void
    {
        $issued = $this->serviceAt($this->fixedNow())->generate(TokenPurpose::PasswordReset);

        self::assertSame(1800, $this->serviceAt($this->fixedNow())->ttlSeconds(TokenPurpose::PasswordReset));
        self::assertSame(
            1800,
            $issued->expiresAt->getTimestamp() - $issued->issuedAt->getTimestamp(),
        );
        self::assertSame(TokenPurpose::PasswordReset, $issued->purpose);
    }

    public function testEmailVerificationExpiresAfterTwentyFourHours(): void
    {
        $issued = $this->serviceAt($this->fixedNow())->generate(TokenPurpose::EmailVerification);

        self::assertSame(86400, $issued->expiresAt->getTimestamp() - $issued->issuedAt->getTimestamp());
        self::assertSame(TokenPurpose::EmailVerification, $issued->purpose);
    }

    public function testExpiryBoundaryIsExpiredAtExpiryInstant(): void
    {
        $service = $this->serviceAt($this->fixedNow());
        $issued = $service->generate(TokenPurpose::PasswordReset);
        $justBefore = self::shifted($issued->expiresAt, '-1 second');
        $justAfter = self::shifted($issued->expiresAt, '+1 second');

        self::assertFalse($service->isExpired($issued->expiresAt, $justBefore));
        self::assertTrue($service->isExpired($issued->expiresAt, $issued->expiresAt));
        self::assertTrue($service->isExpired($issued->expiresAt, $justAfter));
        self::assertFalse($issued->isExpiredAt($justBefore));
        self::assertTrue($issued->isExpiredAt($issued->expiresAt));
    }

    public function testVerifyCombinesHashAndExpiryWithInjectedClock(): void
    {
        $issued = $this->serviceAt($this->fixedNow())->generate(TokenPurpose::PasswordReset);
        $justBefore = self::shifted($issued->expiresAt, '-1 second');

        self::assertTrue($this->serviceAt($justBefore)->verify(
            $issued->rawToken,
            $issued->tokenHash,
            $issued->expiresAt,
        ));
        self::assertFalse($this->serviceAt($issued->expiresAt)->verify(
            $issued->rawToken,
            $issued->tokenHash,
            $issued->expiresAt,
        ));
        self::assertFalse($this->serviceAt($justBefore)->verify(
            'wrong-token',
            $issued->tokenHash,
            $issued->expiresAt,
        ));
    }

    public function testDefaultClockUsesCurrentTime(): void
    {
        $service = new TokenService();
        $before = time();
        $issued = $service->generate(TokenPurpose::PasswordReset);
        $after = time();

        self::assertGreaterThanOrEqual($before, $issued->issuedAt->getTimestamp());
        self::assertLessThanOrEqual($after, $issued->issuedAt->getTimestamp());
    }

    private static function shifted(DateTimeImmutable $time, string $modifier): DateTimeImmutable
    {
        return $time->modify($modifier);
    }

    private static function decodeBase64Url(string $value): string
    {
        $padding = strlen($value) % 4;
        if ($padding > 0) {
            $value .= str_repeat('=', 4 - $padding);
        }

        $decoded = base64_decode(strtr($value, '-_', '+/'), true);
        if ($decoded === false) {
            self::fail('Token must be valid base64url.');
        }

        return $decoded;
    }
}
