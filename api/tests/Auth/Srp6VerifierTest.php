<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth;

use App\Auth\CredentialShapeViolation;
use App\Auth\GameAccountRecord;
use App\Auth\InvalidCredentialShapeException;
use App\Auth\Srp6Verifier;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class Srp6VerifierTest extends TestCase
{
    /**
     * The three executed Python vectors from spikes/srp6/README.md
     * (recorded run, 2026-12-15). Verifier hex is stored little-endian
     * byte order, exactly as it would be bound into binary(32).
     *
     * @return array<string, array{username: string, password: string, saltHex: string, verifierHex: string}>
     */
    public static function pythonVectors(): array
    {
        return [
            'vector 1: mixed-case inputs, sequential salt' => [
                'username' => 'TestUser',
                'password' => 'Pass1234',
                'saltHex' => '000102030405060708090a0b0c0d0e0f101112131415161718191a1b1c1d1e1f',
                'verifierHex' => '66a2e07455b158da896b774346962c90ff29cfdf14ccbb42f7db13e8f8bbf121',
            ],
            'vector 2: lowercase inputs prove uppercasing, 0xff salt' => [
                'username' => 'player_one',
                'password' => 'hunter2',
                'saltHex' => 'ffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffff',
                'verifierHex' => 'c1c0cf7fc376644481ec0afb8579d1e8cf4b5d9d889ed9afd855bea2dab62e33',
            ],
            'vector 3: symbol in password, alternating salt' => [
                'username' => 'admin',
                'password' => 'S3cret!Pass',
                'saltHex' => 'a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5',
                'verifierHex' => 'abb4e867c479c67d32a5f373993310725c322a84b79c05f879604f3f17c36027',
            ],
        ];
    }

    #[DataProvider('pythonVectors')]
    public function testCreateVerifierMatchesPythonVectors(
        string $username,
        string $password,
        string $saltHex,
        string $verifierHex,
    ): void {
        $actual = Srp6Verifier::createVerifier($username, $password, self::hexBytes($saltHex));

        self::assertSame($verifierHex, bin2hex($actual));
        self::assertSame(32, strlen($actual));
    }

    #[DataProvider('pythonVectors')]
    public function testVerifyAcceptsCorrectAndCaseVariantCredentials(
        string $username,
        string $password,
        string $saltHex,
        string $verifierHex,
    ): void {
        $salt = self::hexBytes($saltHex);
        $verifier = self::hexBytes($verifierHex);

        self::assertTrue(Srp6Verifier::verify($username, $password, $salt, $verifier));
        self::assertTrue(Srp6Verifier::verify(
            strtolower($username),
            strtolower($password),
            $salt,
            $verifier,
        ));
        self::assertTrue(Srp6Verifier::verify(
            Srp6Verifier::asciiUpperOnlyLatin($username),
            Srp6Verifier::asciiUpperOnlyLatin($password),
            $salt,
            $verifier,
        ));
    }

    #[DataProvider('pythonVectors')]
    public function testVerifyRejectsWrongPasswordUsernameAndSalt(
        string $username,
        string $password,
        string $saltHex,
        string $verifierHex,
    ): void {
        $salt = self::hexBytes($saltHex);
        $verifier = self::hexBytes($verifierHex);

        self::assertFalse(Srp6Verifier::verify($username, $password . 'X', $salt, $verifier));
        self::assertFalse(Srp6Verifier::verify('WrongUser', $password, $salt, $verifier));

        $wrongSalt = $salt;
        $wrongSalt[0] = chr(ord($salt[0]) ^ 0x01);
        self::assertFalse(Srp6Verifier::verify(
            $username,
            $password,
            $wrongSalt,
            $verifier,
        ));
    }

    public function testAsciiUpperOnlyLatinLeavesNonAsciiUntouched(): void
    {
        self::assertSame('ABCXYZ09_!', Srp6Verifier::asciiUpperOnlyLatin('abcxyz09_!'));
        // é and ß must not become É or SS: full multibyte uppercasing would do both.
        self::assertSame('AéZßZ', Srp6Verifier::asciiUpperOnlyLatin('aézßz'));
        self::assertSame('', Srp6Verifier::asciiUpperOnlyLatin(''));
    }

    public function testGenerateSaltReturns32RandomBytes(): void
    {
        $first = Srp6Verifier::generateSalt();
        $second = Srp6Verifier::generateSalt();

        self::assertSame(32, strlen($first));
        self::assertSame(32, strlen($second));
        self::assertNotSame($first, $second);
    }

    public function testMakeRegistrationDataReturnsUsableSaltAndVerifier(): void
    {
        $data = Srp6Verifier::makeRegistrationData('TestUser', 'Pass1234');

        self::assertSame(32, strlen($data->salt));
        self::assertSame(32, strlen($data->verifier));
        self::assertTrue(Srp6Verifier::verify('testuser', 'pass1234', $data->salt, $data->verifier));
        self::assertFalse(Srp6Verifier::verify('testuser', 'pass12345', $data->salt, $data->verifier));
    }

    public function testCreateVerifierRejectsWrongSaltLength(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Srp6Verifier::createVerifier('admin', 'secret', 'short');
    }

    public function testVerifyRejectsWrongLengthSaltOrVerifier(): void
    {
        $salt = Srp6Verifier::generateSalt();
        $verifier = Srp6Verifier::createVerifier('admin', 'secret', $salt);

        self::assertFalse(Srp6Verifier::verify('admin', 'secret', 'short', $verifier));
        self::assertFalse(Srp6Verifier::verify('admin', 'secret', $salt, 'short'));
    }

    public function testShapeAcceptsBoundaryLengths(): void
    {
        $result = Srp6Verifier::validateCredentialsShape(
            str_repeat('a', 17),
            str_repeat('b', 16),
        );

        self::assertTrue($result->isValid());
        self::assertSame([], $result->violations);
    }

    public function testShapeCountsUtf8CodePointsNotBytes(): void
    {
        // 17 code points in 34 bytes is within the username limit.
        $result = Srp6Verifier::validateCredentialsShape(
            str_repeat('é', 17),
            str_repeat('é', 16),
        );

        self::assertTrue($result->isValid());
    }

    public function testShapeRejectsEmptyAndOverLimitCredentials(): void
    {
        $empty = Srp6Verifier::validateCredentialsShape('', '');
        self::assertTrue($empty->has(CredentialShapeViolation::UsernameEmpty));
        self::assertTrue($empty->has(CredentialShapeViolation::PasswordEmpty));

        $long = Srp6Verifier::validateCredentialsShape(str_repeat('a', 18), str_repeat('b', 17));
        self::assertTrue($long->has(CredentialShapeViolation::UsernameTooLong));
        self::assertTrue($long->has(CredentialShapeViolation::PasswordTooLong));
        self::assertFalse($long->isValid());
    }

    public function testShapeRejectsInvalidUtf8(): void
    {
        $result = Srp6Verifier::validateCredentialsShape("\xFF\xFEuser", "\xC3\x28pass");

        self::assertTrue($result->has(CredentialShapeViolation::UsernameInvalidUtf8));
        self::assertTrue($result->has(CredentialShapeViolation::PasswordInvalidUtf8));
    }

    public function testCreateVerifierThrowsTypedExceptionOnInvalidShape(): void
    {
        try {
            Srp6Verifier::createVerifier(str_repeat('a', 18), 'secret', Srp6Verifier::generateSalt());
            self::fail('Expected InvalidCredentialShapeException.');
        } catch (InvalidCredentialShapeException $exception) {
            self::assertTrue($exception->result->has(CredentialShapeViolation::UsernameTooLong));
            self::assertStringContainsString('username_too_long', $exception->getMessage());
        }
    }

    public function testVerifyReturnsFalseForInvalidShape(): void
    {
        $salt = Srp6Verifier::generateSalt();
        $verifier = Srp6Verifier::createVerifier('admin', 'secret', $salt);

        self::assertFalse(Srp6Verifier::verify(str_repeat('a', 18), 'secret', $salt, $verifier));
        self::assertFalse(Srp6Verifier::verify('admin', str_repeat('b', 17), $salt, $verifier));
    }

    public function testGameAccountRecordHoldsRawRegistrationMaterial(): void
    {
        $data = Srp6Verifier::makeRegistrationData('TestUser', 'Pass1234');
        $record = new GameAccountRecord(1, 'TESTUSER', $data->salt, $data->verifier);

        self::assertSame(1, $record->id);
        self::assertTrue(Srp6Verifier::verify('TestUser', 'Pass1234', $record->salt, $record->verifier));
    }

    public function testGameAccountRecordRejectsInvalidIdAndLengths(): void
    {
        $salt = Srp6Verifier::generateSalt();

        try {
            new GameAccountRecord(0, 'TESTUSER', $salt, $salt);
            self::fail('Expected InvalidArgumentException for id 0.');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            new GameAccountRecord(1, '', $salt, $salt);
            self::fail('Expected InvalidArgumentException for empty username.');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            new GameAccountRecord(1, 'TESTUSER', 'short', $salt);
            self::fail('Expected InvalidArgumentException for short salt.');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            new GameAccountRecord(1, 'TESTUSER', $salt, 'short');
            self::fail('Expected InvalidArgumentException for short verifier.');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }
    }

    private static function hexBytes(string $hex): string
    {
        $bytes = hex2bin($hex);
        if ($bytes === false) {
            self::fail('Vector hex must decode.');
        }

        return $bytes;
    }
}
