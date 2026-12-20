<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Mail;

use App\Mail\EmailTokenLinkFactory;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class EmailTokenLinkFactoryTest extends TestCase
{
    public function testPasswordResetUrlWithBaseWithoutTrailingSlash(): void
    {
        $factory = new EmailTokenLinkFactory('https://example.com');

        self::assertSame(
            'https://example.com/auth/password/reset?token=abc123',
            $factory->passwordResetUrl('abc123'),
        );
    }

    public function testPasswordResetUrlWithBaseWithTrailingSlash(): void
    {
        $factory = new EmailTokenLinkFactory('https://example.com/');

        self::assertSame(
            'https://example.com/auth/password/reset?token=abc123',
            $factory->passwordResetUrl('abc123'),
        );
    }

    public function testVerifyEmailUrlWithBaseWithTrailingSlash(): void
    {
        $factory = new EmailTokenLinkFactory('https://example.com/');

        self::assertSame(
            'https://example.com/auth/verify-email?token=abc123',
            $factory->verifyEmailUrl('abc123'),
        );
    }

    public function testVerifyEmailUrlWithBasePathPrefixAndTrailingSlash(): void
    {
        $factory = new EmailTokenLinkFactory('https://example.com/app/');

        self::assertSame(
            'https://example.com/app/auth/verify-email?token=abc123',
            $factory->verifyEmailUrl('abc123'),
        );
    }

    public function testTokenIsRawUrlEncoded(): void
    {
        $factory = new EmailTokenLinkFactory('https://example.com');

        self::assertSame(
            'https://example.com/auth/password/reset?token=a%2Bb%2Fc%3Dd%26e',
            $factory->passwordResetUrl('a+b/c=d&e'),
        );
    }

    public function testBaseUrlCallableIsResolved(): void
    {
        $factory = new EmailTokenLinkFactory(static fn (): string => 'https://example.com/');

        self::assertSame(
            'https://example.com/auth/verify-email?token=abc123',
            $factory->verifyEmailUrl('abc123'),
        );
    }

    public function testBaseUrlCallableIsResolvedOnEachCall(): void
    {
        $baseUrl = 'https://one.example.com';
        $factory = new EmailTokenLinkFactory(static function () use (&$baseUrl): string {
            return $baseUrl;
        });

        self::assertSame(
            'https://one.example.com/auth/password/reset?token=abc123',
            $factory->passwordResetUrl('abc123'),
        );

        $baseUrl = 'https://two.example.com/';
        self::assertSame(
            'https://two.example.com/auth/password/reset?token=abc123',
            $factory->passwordResetUrl('abc123'),
        );
    }

    public function testEmptyTokenIsRejected(): void
    {
        $factory = new EmailTokenLinkFactory('https://example.com');

        $this->expectException(InvalidArgumentException::class);

        $factory->passwordResetUrl('');
    }

    public function testTokenWithWhitespaceIsRejected(): void
    {
        $factory = new EmailTokenLinkFactory('https://example.com');

        $this->expectException(InvalidArgumentException::class);

        $factory->verifyEmailUrl('abc 123');
    }

    public function testEmptyBaseUrlIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new EmailTokenLinkFactory('');
    }

    public function testWhitespaceOnlyBaseUrlIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new EmailTokenLinkFactory('   ');
    }

    public function testBaseUrlWithQueryStringIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new EmailTokenLinkFactory('https://example.com/?source=email');
    }

    public function testCallableReturningEmptyBaseUrlIsRejectedOnUse(): void
    {
        $factory = new EmailTokenLinkFactory(static fn (): string => '');

        $this->expectException(InvalidArgumentException::class);

        $factory->verifyEmailUrl('abc123');
    }

    public function testPlainHttpBaseForRemoteHostIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new EmailTokenLinkFactory('http://evil.example');
    }

    public function testPlainHttpBaseForLocalhostIsAccepted(): void
    {
        $factory = new EmailTokenLinkFactory('http://localhost:8910');

        self::assertSame(
            'http://localhost:8910/auth/password/reset?token=abc123',
            $factory->passwordResetUrl('abc123'),
        );
    }

    public function testPlainHttpBaseForLoopbackHostsIsAccepted(): void
    {
        foreach (['http://127.0.0.1:8910', 'http://[::1]:8910'] as $baseUrl) {
            $factory = new EmailTokenLinkFactory($baseUrl);

            self::assertStringStartsWith($baseUrl . '/auth/', $factory->verifyEmailUrl('abc123'));
        }
    }

    public function testHttpsBaseForRemoteHostIsAccepted(): void
    {
        $factory = new EmailTokenLinkFactory('https://wow.example.com');

        self::assertSame(
            'https://wow.example.com/auth/verify-email?token=abc123',
            $factory->verifyEmailUrl('abc123'),
        );
    }

    public function testNonHttpSchemesAndSchemelessBasesAreRejected(): void
    {
        foreach (['ftp://example.com', 'example.com', '//example.com', 'javascript:alert(1)'] as $baseUrl) {
            try {
                new EmailTokenLinkFactory($baseUrl);
                self::fail('Base URL must be rejected: ' . $baseUrl);
            } catch (InvalidArgumentException $exception) {
                self::assertStringNotContainsString($baseUrl, $exception->getMessage());
            }
        }
    }

    public function testCallableReturningRemoteHttpBaseIsRejectedOnUse(): void
    {
        $factory = new EmailTokenLinkFactory(static fn (): string => 'http://evil.example');

        $this->expectException(InvalidArgumentException::class);

        $factory->passwordResetUrl('abc123');
    }

    public function testExceptionMessagesNeverContainTheToken(): void
    {
        $factory = new EmailTokenLinkFactory('https://example.com');

        try {
            $factory->passwordResetUrl('SECRET-T0KEN with space');
            self::fail('Expected InvalidArgumentException.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringNotContainsString('SECRET-T0KEN', $exception->getMessage());
        }
    }
}
