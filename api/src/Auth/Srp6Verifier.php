<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth;

use InvalidArgumentException;

/**
 * Only place SRP6 maths lives. Nothing secret is stored here.
 * Fuck this up and every login fails like a wrong password.
 * Recipe: SHA1(UPPER(user) + ":" + UPPER(pass)), then SHA1(salt
 * + that hash), then 7 to that power mod N. Verifier: 32 bytes,
 * little-endian, padded on the right. Full sources and byte-order
 * notes: spikes/srp6/README.md and AzerothCore SRP6.cpp:26-47.
 * UPPER is ASCII a-z only, byte by byte. Never mb_strtoupper.
 */
final class Srp6Verifier
{
    public const int SALT_LENGTH = 32;
    public const int VERIFIER_LENGTH = 32;
    public const int USERNAME_MIN_CODE_POINTS = 1;
    public const int USERNAME_MAX_CODE_POINTS = 17;
    public const int PASSWORD_MIN_CODE_POINTS = 1;
    public const int PASSWORD_MAX_CODE_POINTS = 16;

    private const int G = 7;

    // SRP6.cpp:27, integer value read most-significant hex digit first.
    private const string N_HEX = '894B645E89E1535BBDAD5B8B290650530801B18EBFBF5E8FAB3C82872A3E9BB7';

    public static function generateSalt(): string
    {
        return random_bytes(self::SALT_LENGTH);
    }

    public static function createVerifier(string $username, string $password, string $salt): string
    {
        if (strlen($salt) !== self::SALT_LENGTH) {
            throw new InvalidArgumentException('Salt must be 32 raw bytes.');
        }

        $shape = self::validateCredentialsShape($username, $password);
        if (!$shape->isValid()) {
            throw new InvalidCredentialShapeException($shape);
        }

        return self::calculateVerifier($username, $password, $salt);
    }

    public static function verify(
        string $username,
        string $candidatePassword,
        string $salt,
        string $expectedVerifier,
    ): bool {
        if (strlen($salt) !== self::SALT_LENGTH || strlen($expectedVerifier) !== self::VERIFIER_LENGTH) {
            return false;
        }

        if (!self::validateCredentialsShape($username, $candidatePassword)->isValid()) {
            return false;
        }

        $recomputed = self::calculateVerifier($username, $candidatePassword, $salt);

        try {
            return hash_equals($expectedVerifier, $recomputed);
        } finally {
            unset($recomputed);
        }
    }

    public static function makeRegistrationData(string $username, string $password): Srp6RegistrationData
    {
        $salt = self::generateSalt();

        return new Srp6RegistrationData(
            salt: $salt,
            verifier: self::createVerifier($username, $password, $salt),
        );
    }

    public static function validateCredentialsShape(string $username, string $password): CredentialShapeResult
    {
        $violations = [];

        if (!mb_check_encoding($username, 'UTF-8')) {
            $violations[] = CredentialShapeViolation::UsernameInvalidUtf8;
        } else {
            $usernameLength = mb_strlen($username, 'UTF-8');
            if ($usernameLength < self::USERNAME_MIN_CODE_POINTS) {
                $violations[] = CredentialShapeViolation::UsernameEmpty;
            } elseif ($usernameLength > self::USERNAME_MAX_CODE_POINTS) {
                $violations[] = CredentialShapeViolation::UsernameTooLong;
            }
        }

        if (!mb_check_encoding($password, 'UTF-8')) {
            $violations[] = CredentialShapeViolation::PasswordInvalidUtf8;
        } else {
            $passwordLength = mb_strlen($password, 'UTF-8');
            if ($passwordLength < self::PASSWORD_MIN_CODE_POINTS) {
                $violations[] = CredentialShapeViolation::PasswordEmpty;
            } elseif ($passwordLength > self::PASSWORD_MAX_CODE_POINTS) {
                $violations[] = CredentialShapeViolation::PasswordTooLong;
            }
        }

        return new CredentialShapeResult($violations);
    }

    /**
     * ASCII a-z only, every other byte untouched. Safe for UTF-8:
     * multibyte bytes are 0x80+, so no ASCII byte inside a character
     * can be hit by accident. Do not "improve" this with mb_strtoupper.
     */
    public static function asciiUpperOnlyLatin(string $value): string
    {
        return strtr($value, 'abcdefghijklmnopqrstuvwxyz', 'ABCDEFGHIJKLMNOPQRSTUVWXYZ');
    }

    private static function calculateVerifier(string $username, string $password, string $salt): string
    {
        try {
            $h1 = sha1(
                self::asciiUpperOnlyLatin($username) . ':' . self::asciiUpperOnlyLatin($password),
                true,
            );
            $h2 = sha1($salt . $h1, true);

            $h2Int = gmp_import($h2, 1, GMP_LSW_FIRST);
            $verifierInt = gmp_powm(gmp_init(self::G), $h2Int, gmp_init(self::N_HEX, 16));

            $bytes = gmp_export($verifierInt, 1, GMP_LSW_FIRST);

            return str_pad($bytes, self::VERIFIER_LENGTH, "\x00", STR_PAD_RIGHT);
        } finally {
            unset($h1, $h2, $h2Int, $verifierInt, $bytes);
        }
    }
}
