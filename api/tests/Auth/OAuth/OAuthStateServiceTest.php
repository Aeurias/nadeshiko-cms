<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth\OAuth;

use App\Auth\OAuth\OAuthStateService;
use DateTimeImmutable;
use LogicException;
use PHPUnit\Framework\TestCase;

final class OAuthStateServiceTest extends TestCase
{
    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->now = new DateTimeImmutable('2026-12-16 12:00:00 UTC');
    }

    public function testIssueVerifiesAndHasExpectedShape(): void
    {
        $service = $this->makeService();

        $state = $service->issue();

        self::assertMatchesRegularExpression('/\A[A-Za-z0-9_-]+\.[0-9a-f]{64}\z/', $state);
        self::assertTrue($service->verify($state));
        self::assertNotSame($state, $service->issue(), 'Each issue must mint a fresh random token.');
    }

    public function testTamperedMacFails(): void
    {
        $service = $this->makeService();
        $state = $service->issue();
        $tampered = $state;
        $lastCharacter = $tampered[strlen($tampered) - 1];
        $tampered[strlen($tampered) - 1] = $lastCharacter === '0' ? '1' : '0';

        self::assertFalse($service->verify($tampered));
    }

    public function testTamperedPayloadFails(): void
    {
        $service = $this->makeService();
        $state = $service->issue();
        $tampered = $state;
        $tampered[0] = $tampered[0] === 'A' ? 'B' : 'A';

        self::assertFalse($service->verify($tampered));
    }

    public function testStateFromAnotherKeyFails(): void
    {
        $state = $this->makeService()->issue();

        self::assertFalse($this->makeService('a-different-key')->verify($state));
    }

    public function testExpiryBoundary(): void
    {
        $service = $this->makeService();
        $state = $service->issue();

        $this->now = $this->now->modify('+599 seconds');
        self::assertTrue($service->verify($state), 'One second before expiry must still verify.');

        $this->now = $this->now->modify('+1 second');
        self::assertFalse($service->verify($state), 'At expiry the state must no longer verify.');

        $this->now = $this->now->modify('+1 second');
        self::assertFalse($service->verify($state), 'Past expiry the state must not verify.');
    }

    public function testMalformedStatesFail(): void
    {
        $service = $this->makeService();

        self::assertFalse($service->verify(''));
        self::assertFalse($service->verify('no-dot-present'));
        self::assertFalse($service->verify('.'));
        self::assertFalse($service->verify('.abcdef'));
        self::assertFalse($service->verify('abcdef.'));
        self::assertFalse($service->verify('not base64url!.0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef'));
    }

    public function testEmptyKeyThrowsInsteadOfFallingBack(): void
    {
        $service = $this->makeService('');

        try {
            $service->issue();
            self::fail('An empty OAuth state key must throw.');
        } catch (LogicException $exception) {
            self::assertSame('OAuth state key must be configured.', $exception->getMessage());
        }

        try {
            $service->verify('whatever.whatever');
            self::fail('An empty OAuth state key must throw on verify too.');
        } catch (LogicException $exception) {
            self::assertSame('OAuth state key must be configured.', $exception->getMessage());
        }
    }

    public function testWhitespaceOnlyKeyThrows(): void
    {
        $service = $this->makeService("  \t ");

        try {
            $service->issue();
            self::fail('A whitespace-only OAuth state key must throw.');
        } catch (LogicException $exception) {
            self::assertSame('OAuth state key must be configured.', $exception->getMessage());
        }
    }

    public function testIssuedStateKeepsTheCodeVerifierRecoverableOnlyThroughTheService(): void
    {
        $service = $this->makeService();

        $pair = $service->issuePair();

        self::assertSame($pair['codeVerifier'], $service->verifyAndExtractVerifier($pair['state']));
        $payloadSegment = substr($pair['state'], 0, (int) strrpos($pair['state'], '.'));
        $decoded = base64_decode(
            strtr($payloadSegment, '-_', '+/') . str_repeat('=', (4 - strlen($payloadSegment) % 4) % 4),
            true,
        );
        self::assertIsString($decoded);
        self::assertStringNotContainsString(
            $pair['codeVerifier'],
            $decoded,
            'The state travels in the authorization URL, so it must not reveal the PKCE verifier.',
        );
    }

    public function testSealedStateWithTamperedCiphertextFails(): void
    {
        $service = $this->makeService();
        $state = $service->issuePair()['state'];
        $separator = (int) strrpos($state, '.');
        $payloadSegment = substr($state, 0, $separator);
        $payloadSegment[0] = $payloadSegment[0] === 'A' ? 'B' : 'A';

        self::assertFalse($service->verify($payloadSegment . substr($state, $separator)));
    }

    private function makeService(string $key = 'test-oauth-state-key'): OAuthStateService
    {
        return new OAuthStateService(
            static fn (): string => $key,
            function (): DateTimeImmutable {
                return $this->now;
            },
        );
    }
}
