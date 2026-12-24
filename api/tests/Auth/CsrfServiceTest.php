<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth;

use App\Session\CsrfService;
use LogicException;
use PHPUnit\Framework\TestCase;

final class CsrfServiceTest extends TestCase
{
    public function testStrictModeThrowsOnEmptyConfiguredKeyWithoutKeyMaterial(): void
    {
        $service = new CsrfService(static fn (): string => '', requireConfiguredKey: true);
        $token = $service->issuePreAuthToken();

        try {
            $service->preAuthCookieValue($token);
            self::fail('Expected a LogicException for an empty APP_KEY in strict mode.');
        } catch (LogicException $exception) {
            self::assertSame(LogicException::class, $exception::class);
            self::assertSame('APP_KEY must be configured.', $exception->getMessage());
            self::assertStringNotContainsString($token, $exception->getMessage());
            self::assertStringNotContainsString('test-app-key', $exception->getMessage());
        }
    }

    public function testStrictModeVerifyPreAuthAlsoThrowsOnEmptyConfiguredKey(): void
    {
        $service = new CsrfService(static fn (): string => '', requireConfiguredKey: true);
        $token = $service->issuePreAuthToken();

        try {
            $service->verifyPreAuth($token . '.some-mac', $token);
            self::fail('Expected a LogicException for an empty APP_KEY in strict mode.');
        } catch (LogicException $exception) {
            self::assertSame('APP_KEY must be configured.', $exception->getMessage());
        }
    }

    public function testNonStrictModeStillIssuesAndVerifiesWithEmptyConfiguredKey(): void
    {
        $service = new CsrfService(static fn (): string => '');

        $token = $service->issuePreAuthToken();
        $cookieValue = $service->preAuthCookieValue($token);

        self::assertNotSame('', $token);
        self::assertTrue($service->verifyPreAuth($cookieValue, $token));
        self::assertFalse($service->verifyPreAuth($cookieValue, 'wrong-token'));
    }

    public function testConfiguredKeyIsUnaffectedByStrictMode(): void
    {
        $service = new CsrfService(
            static fn (): string => 'configured-test-key',
            requireConfiguredKey: true,
        );

        $token = $service->issuePreAuthToken();
        $cookieValue = $service->preAuthCookieValue($token);

        self::assertTrue($service->verifyPreAuth($cookieValue, $token));
        self::assertSame(
            $token . '.' . hash_hmac('sha256', $token, 'configured-test-key'),
            $cookieValue,
        );

        $otherService = new CsrfService(
            static fn (): string => 'a-different-key',
            requireConfiguredKey: true,
        );
        self::assertFalse($otherService->verifyPreAuth($cookieValue, $token));
    }

    public function testConcurrentFirstLoadTokensDoNotCrossVerify(): void
    {
        $service = new CsrfService(static fn (): string => 'race-test-key');

        $firstToken = $service->issuePreAuthToken();
        $secondToken = $service->issuePreAuthToken();
        self::assertNotSame($firstToken, $secondToken);

        $firstField = $service->preAuthCookieValue($firstToken);
        $secondCookie = $service->preAuthCookieValue($secondToken);

        self::assertFalse($service->verifyPreAuth($secondCookie, $firstField));
        self::assertFalse($service->verifyPreAuth($firstField, $secondCookie));
    }

    public function testSignedCookieValueMatchesItsOwnFieldValue(): void
    {
        $service = new CsrfService(static fn (): string => 'race-test-key');
        $token = $service->issuePreAuthToken();
        $signed = $service->preAuthCookieValue($token);

        self::assertTrue($service->verifyPreAuth($signed, $signed));
        self::assertTrue($service->verifyPreAuth($signed, $token));
    }

    public function testSignedFieldTokenNeedsAValidMacAndAValidCookie(): void
    {
        $service = new CsrfService(static fn (): string => 'mac-test-key');

        $token = $service->issuePreAuthToken();
        $cookie = $service->preAuthCookieValue($token);
        $signed = $service->preAuthCookieValue($token);

        self::assertFalse($service->verifyPreAuth($cookie, $token . '.forged-mac'));
        self::assertFalse($service->verifyPreAuth('forged', $signed));
        self::assertFalse($service->verifyPreAuth($cookie, 'unsigned-token'));
    }
}
