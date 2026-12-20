<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Log;

use App\Log\LogScrubber;
use PHPUnit\Framework\TestCase;

/**
 * Canary tests for the denylist scrubber: fake secret values are
 * embedded in log-shaped strings and nested arrays, and must never
 * survive scrubbing, while benign log text stays intact.
 */
final class LogScrubberTest extends TestCase
{
    private const string PASSWORD_CANARY = 'Canary-Passw0rd!-do-not-log';

    private const string TOKEN_CANARY = 'canary-token-value-1234567890';

    private const string SALT_HEX_CANARY = 'abababababababababababababababababababababababababababababababab';

    private const string VERIFIER_HEX_CANARY = 'cdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcd';

    private const string COOKIE_CANARY = 'canary-session-cookie-value-99';

    private const string APP_KEY_CANARY = 'canary-app-key-value-12345678';

    public function testExtraSecretsAreReplacedWhereverTheyAppear(): void
    {
        $text = 'boot key=' . self::APP_KEY_CANARY . ' again ' . self::APP_KEY_CANARY . ' done';

        $scrubbed = LogScrubber::scrubString($text, [self::APP_KEY_CANARY]);

        self::assertSame('boot key=[redacted] again [redacted] done', $scrubbed);
        self::assertStringNotContainsString(self::APP_KEY_CANARY, $scrubbed);
    }

    public function testExtraSecretsBelowEightCharactersAreIgnored(): void
    {
        self::assertSame('code abc123 done', LogScrubber::scrubString('code abc123 done', ['abc123']));
    }

    public function testPasswordAssignmentsAreScrubbedInCommonShapes(): void
    {
        $cases = [
            'password=' . self::PASSWORD_CANARY . ' attempt rejected',
            'Password: ' . self::PASSWORD_CANARY . ' attempt rejected',
            '"password":"' . self::PASSWORD_CANARY . '" attempt rejected',
            "'passwd' => '" . self::PASSWORD_CANARY . "' attempt rejected",
            'PASSWORD=' . self::PASSWORD_CANARY . ' attempt rejected',
            'user_password=' . self::PASSWORD_CANARY . ' attempt rejected',
        ];

        foreach ($cases as $text) {
            $scrubbed = LogScrubber::scrubString($text);
            self::assertStringNotContainsString(self::PASSWORD_CANARY, $scrubbed, $text);
            self::assertStringContainsString('[redacted]', $scrubbed, $text);
            self::assertStringContainsString('attempt rejected', $scrubbed, $text);
        }
    }

    public function testQuotedAssignmentValuesAreScrubbedAsAUnit(): void
    {
        $cases = [
            ['"authorization":"Basic abcdefghijkl"', '"authorization":"[redacted]"'],
            ["authorization='Basic abcdefghijkl'", "authorization='[redacted]'"],
            ['"token":"quoted value here"', '"token":"[redacted]"'],
            ["token: 'a b c' tail", "token: '[redacted]' tail"],
        ];

        foreach ($cases as [$text, $expected]) {
            self::assertSame($expected, LogScrubber::scrubString($text), $text);
        }
    }

    public function testBareAssignmentTokenIsStillScrubbed(): void
    {
        self::assertSame(
            'password=[redacted] attempt rejected',
            LogScrubber::scrubString('password=hunter2 attempt rejected'),
        );
    }

    public function testAuthorizationAndBearerCredentialsAreScrubbed(): void
    {
        $cases = [
            'Authorization: Bearer ' . self::TOKEN_CANARY,
            'Authorization: Basic ' . self::TOKEN_CANARY,
            'authorization=' . self::TOKEN_CANARY,
            'sent Bearer ' . self::TOKEN_CANARY . ' upstream',
        ];

        foreach ($cases as $text) {
            $scrubbed = LogScrubber::scrubString($text);
            self::assertStringNotContainsString(self::TOKEN_CANARY, $scrubbed, $text);
        }

        self::assertSame(
            'Authorization: [redacted]',
            LogScrubber::scrubString('Authorization: Bearer ' . self::TOKEN_CANARY),
        );
        self::assertSame(
            'sent Bearer [redacted] upstream',
            LogScrubber::scrubString('sent Bearer ' . self::TOKEN_CANARY . ' upstream'),
        );
    }

    public function testSignedUrlTokenParameterIsScrubbed(): void
    {
        $scrubbed = LogScrubber::scrubString(
            'GET /auth/password/reset?token=' . self::TOKEN_CANARY . '&next=/profile 200',
        );

        self::assertStringNotContainsString(self::TOKEN_CANARY, $scrubbed);
        self::assertStringContainsString('next=/profile', $scrubbed);
        self::assertStringContainsString('200', $scrubbed);
    }

    public function testLongHexInTokenContextsIsScrubbed(): void
    {
        $saltText = 'login salt ' . self::SALT_HEX_CANARY . ' for HERO';
        $scrubbedSalt = LogScrubber::scrubString($saltText);
        self::assertStringNotContainsString(self::SALT_HEX_CANARY, $scrubbedSalt);
        self::assertStringContainsString('for HERO', $scrubbedSalt);

        $verifierText = 'verifier=' . self::VERIFIER_HEX_CANARY;
        $scrubbedVerifier = LogScrubber::scrubString($verifierText);
        self::assertStringNotContainsString(self::VERIFIER_HEX_CANARY, $scrubbedVerifier);
    }

    public function testCookieAssignmentIsScrubbed(): void
    {
        $scrubbed = LogScrubber::scrubString('Cookie: session=' . self::COOKIE_CANARY . '; theme=dark');

        self::assertStringNotContainsString(self::COOKIE_CANARY, $scrubbed);
        self::assertStringContainsString('theme=dark', $scrubbed);
    }

    public function testBenignLogTextIsPreserved(): void
    {
        $requestId = str_repeat('ef', 32);
        $text = 'user HERO signed in from 203.0.113.9 request ' . $requestId . ' status ok attempts 2';

        self::assertSame($text, LogScrubber::scrubString($text));
    }

    public function testScrubArrayRedactsSensitiveKeysRecursively(): void
    {
        $data = [
            'username' => 'HERO',
            'status' => 'ok',
            'attempts' => 2,
            'credentials' => [
                'Password' => self::PASSWORD_CANARY,
                'salt' => self::SALT_HEX_CANARY,
                'verifier' => self::VERIFIER_HEX_CANARY,
                'session_cookie' => self::COOKIE_CANARY,
                'Authorization' => 'Bearer ' . self::TOKEN_CANARY,
                'note' => 'last reset token: ' . self::TOKEN_CANARY,
            ],
            'history' => [
                ['api_key' => self::APP_KEY_CANARY],
            ],
        ];

        $scrubbed = LogScrubber::scrubArray($data, [self::APP_KEY_CANARY]);
        $encoded = (string) json_encode($scrubbed);

        foreach ($this->canaries() as $canary) {
            self::assertStringNotContainsString($canary, $encoded);
        }

        self::assertSame('HERO', $scrubbed['username']);
        self::assertSame('ok', $scrubbed['status']);
        self::assertSame(2, $scrubbed['attempts']);
        self::assertSame('[redacted]', $scrubbed['credentials']['Password']);
        self::assertSame('[redacted]', $scrubbed['credentials']['session_cookie']);
    }

    public function testScrubArrayKeyMatchingIsCaseInsensitive(): void
    {
        $data = [
            'PASSWORD' => self::PASSWORD_CANARY,
            'PaSsWoRd_HaSh' => self::PASSWORD_CANARY,
            'Api_Key' => self::TOKEN_CANARY,
            'APIKEY' => self::TOKEN_CANARY,
            'SALT' => self::SALT_HEX_CANARY,
            'mySECRET' => self::TOKEN_CANARY,
            '_token' => self::TOKEN_CANARY,
            'username' => 'HERO',
        ];

        $scrubbed = LogScrubber::scrubArray($data);

        foreach (['PASSWORD', 'PaSsWoRd_HaSh', 'Api_Key', 'APIKEY', 'SALT', 'mySECRET', '_token'] as $key) {
            self::assertSame('[redacted]', $scrubbed[$key], $key);
        }

        self::assertSame('HERO', $scrubbed['username']);
    }

    /**
     * @return list<string>
     */
    private function canaries(): array
    {
        return [
            self::PASSWORD_CANARY,
            self::TOKEN_CANARY,
            self::SALT_HEX_CANARY,
            self::VERIFIER_HEX_CANARY,
            self::COOKIE_CANARY,
            self::APP_KEY_CANARY,
        ];
    }
}
