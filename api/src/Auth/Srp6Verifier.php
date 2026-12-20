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
 * AzerothCore WotLK SRP6 registration verifier and login recompute.
 *
 * This is the only class that touches verifier maths. It stores nothing:
 * the password, the intermediate hash and the candidate verifier live only
 * as locals for the duration of one call. Plaintext passwords and password
 * hashes are never stored by this service, so the game password stays the
 * root credential while only a salt and verifier reach the database.
 *
 * Recipe (spikes/srp6/README.md, pinned AzerothCore commit 557c5d4):
 *   h1 = SHA1(UPPER(username) . ':' . UPPER(password))   raw bytes
 *   h2 = SHA1(salt_bytes . h1_bytes)                     raw bytes
 *   v  = 7^h2 mod N, with h2 read as a little-endian integer
 *   verifier stored as 32 little-endian bytes, zero-padded on the right
 *
 * Sources:
 *   - g = 7 and N: src/common/Cryptography/Authentication/SRP6.cpp:26-27
 *   - verifier maths: SRP6.cpp:39-47
 *   - h2 little-endian import: src/common/Cryptography/BigNumber.h:38 and
 *     BigNumber.cpp:57-63 (BN_lebin2bn, littleEndian defaults to true)
 *   - verifier export: BigNumber.h:120-126 and BigNumber.cpp:185-189
 *     (BN_bn2lebinpad, so 32 little-endian bytes, right zero-padded)
 *   - ASCII-only uppercasing: SRP6.h:43-47, Util.h:95-106 and 306-309,
 *     entry point Util.cpp:532-543 (Utf8ToUpperOnlyLatin)
 *   - limits: MAX_ACCOUNT_STR 17 and MAX_PASS_STR 16 (AccountMgr.h:35-36);
 *     ValidateAccountString rejects only over-limit or invalid UTF-8, so
 *     17 and 16 code points are allowed (AccountMgr.cpp:34-47)
 *
 * UPPER here means ASCII a-z only, mapped explicitly byte by byte.
 * Full multibyte uppercasing must never be used: it also uppercases
 * non-ASCII letters (for example é to É) and would produce a
 * different verifier.
 *
 * Byte order with GMP, explicitly:
 *   - N is read by gmp_init(N, 16), most-significant hex digit first.
 *   - h2 import uses word size 1 with GMP_LSW_FIRST, so the first digest
 *     byte is the least significant: int.from_bytes(h2, 'little').
 *   - verifier export uses word size 1 with GMP_LSW_FIRST (least
 *     significant byte first) and str_pad on the right restores the
 *     trailing high zero bytes to exactly 32 bytes.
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
     * Uppercase ASCII a-z only, leaving every other byte untouched.
     *
     * The explicit a-z mapping is byte-safe for UTF-8 input: multibyte
     * sequences use bytes of 0x80 and above, so no ASCII byte inside a
     * multibyte character can be rewritten by accident.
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
