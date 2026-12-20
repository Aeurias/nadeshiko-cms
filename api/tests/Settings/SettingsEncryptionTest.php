<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Settings;

use App\Settings\SettingsDecryptionException;
use App\Settings\SettingsEncryption;
use LogicException;
use PHPUnit\Framework\TestCase;

final class SettingsEncryptionTest extends TestCase
{
    public function testRoundTripReturnsThePlainText(): void
    {
        $encryption = self::encryptionFor('correct-test-key-0123456789abcdef');

        $stored = $encryption->encrypt('a plain secret value');

        self::assertStringStartsWith('enc:v1:', $stored);
        self::assertStringNotContainsString('a plain secret value', $stored);
        self::assertSame('a plain secret value', $encryption->decrypt($stored));
    }

    public function testRoundTripHandlesAnEmptyString(): void
    {
        $encryption = self::encryptionFor('correct-test-key-0123456789abcdef');

        $stored = $encryption->encrypt('');

        self::assertTrue($encryption->isEncrypted($stored));
        self::assertSame('', $encryption->decrypt($stored));
    }

    public function testRoundTripHandlesUnicode(): void
    {
        $encryption = self::encryptionFor('correct-test-key-0123456789abcdef');
        $plain = 'café — 設定 🔑';

        self::assertSame($plain, $encryption->decrypt($encryption->encrypt($plain)));
    }

    public function testTwoEncryptionsOfTheSamePlainTextDiffer(): void
    {
        $encryption = self::encryptionFor('correct-test-key-0123456789abcdef');

        $first = $encryption->encrypt('same value');
        $second = $encryption->encrypt('same value');

        self::assertNotSame($first, $second);
        self::assertSame('same value', $encryption->decrypt($first));
        self::assertSame('same value', $encryption->decrypt($second));
    }

    public function testTamperedCiphertextThrows(): void
    {
        $encryption = self::encryptionFor('correct-test-key-0123456789abcdef');
        $stored = $encryption->encrypt('tamper target value');

        $payload = base64_decode(substr($stored, strlen('enc:v1:')), true);
        self::assertIsString($payload);
        $payload[strlen($payload) - 1] = $payload[strlen($payload) - 1] === "\0" ? "\1" : "\0";
        $tampered = 'enc:v1:' . base64_encode($payload);

        $this->expectException(SettingsDecryptionException::class);
        $this->expectExceptionMessageIs('Stored setting could not be decrypted.');
        $encryption->decrypt($tampered);
    }

    public function testDecryptWithTheWrongKeyThrows(): void
    {
        $encryption = self::encryptionFor('correct-test-key-0123456789abcdef');
        $wrongKey = self::encryptionFor('a different key with plenty of length!!');
        $stored = $encryption->encrypt('locked value');

        $this->expectException(SettingsDecryptionException::class);
        $this->expectExceptionMessageIs('Stored setting could not be decrypted.');
        $wrongKey->decrypt($stored);
    }

    public function testDecryptWithoutThePrefixThrows(): void
    {
        $encryption = self::encryptionFor('correct-test-key-0123456789abcdef');

        $this->expectException(SettingsDecryptionException::class);
        $this->expectExceptionMessageIs('Stored setting could not be decrypted.');
        $encryption->decrypt('plain text without a prefix');
    }

    public function testDecryptWithMalformedBase64Throws(): void
    {
        $encryption = self::encryptionFor('correct-test-key-0123456789abcdef');

        $this->expectException(SettingsDecryptionException::class);
        $this->expectExceptionMessageIs('Stored setting could not be decrypted.');
        $encryption->decrypt('enc:v1:%%%not-base64%%%');
    }

    public function testDecryptWithATruncatedPayloadThrows(): void
    {
        $encryption = self::encryptionFor('correct-test-key-0123456789abcdef');
        $stored = 'enc:v1:' . base64_encode('too short');

        $this->expectException(SettingsDecryptionException::class);
        $this->expectExceptionMessageIs('Stored setting could not be decrypted.');
        $encryption->decrypt($stored);
    }

    public function testEmptyConfiguredKeyThrowsOnEncrypt(): void
    {
        $encryption = self::encryptionFor('   ');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('Settings encryption key must be configured.');
        $encryption->encrypt('value');
    }

    public function testEmptyConfiguredKeyThrowsOnDecrypt(): void
    {
        $encryption = self::encryptionFor('');
        $stored = 'enc:v1:' . base64_encode(str_repeat('a', 28));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('Settings encryption key must be configured.');
        $encryption->decrypt($stored);
    }

    public function testIsEncryptedChecksThePrefix(): void
    {
        $encryption = self::encryptionFor('correct-test-key-0123456789abcdef');

        self::assertTrue($encryption->isEncrypted($encryption->encrypt('value')));
        self::assertTrue($encryption->isEncrypted('enc:v1:anything'));
        self::assertFalse($encryption->isEncrypted('plain value'));
        self::assertFalse($encryption->isEncrypted('enc:v2:anything'));
        self::assertFalse($encryption->isEncrypted(''));
    }

    private static function encryptionFor(string $configuredKey): SettingsEncryption
    {
        return new SettingsEncryption(static fn (): string => $configuredKey);
    }
}
