<?php
/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * SRP6 spike, PHP mirror of srp6_vectors.py.
 *
 * STATUS: NOT EXECUTED on the Windows spike host (no PHP installed
 * there). Run it inside a PHP container (with ext-gmp) before trusting
 * it. The hard-coded expected verifier values below come from a real,
 * passing run of srp6_vectors.py on 2026-12-15.
 */

declare(strict_types=1);

/**
 * AzerothCore WotLK SRP6 registration verifier (salt + verifier only).
 *
 * Recipe:
 *   h1 = SHA1(UPPER(username) . ":" . UPPER(password))   raw bytes
 *   h2 = SHA1(salt_bytes . h1_bytes)                     raw bytes
 *   v  = g^h2 mod N, with h2 read as a little-endian integer
 *   verifier stored as 32 little-endian bytes, zero-padded on the right
 *   salt is 32 random raw bytes
 *
 * Byte order, explicitly:
 *   - N: gmp_init(N_HEX, 16) reads the hex string most-significant
 *     digit first, which is the integer value itself. Byte order in
 *     storage does not enter into it.
 *   - h2 import: gmp_import($h2, 1, GMP_LSW_FIRST). Word size 1 means
 *     one byte per word, so the within-word endian flag would be
 *     inert; the deciding flag is the word order. GMP_LSW_FIRST makes
 *     the first byte the least significant word, i.e. the integer is
 *     little-endian: int.from_bytes(h2, "little") in the Python spike.
 *   - verifier export: gmp_export($v, 1, GMP_LSW_FIRST) writes the
 *     least significant byte first (little-endian storage) and omits
 *     trailing most-significant zero bytes. str_pad(..., STR_PAD_RIGHT)
 *     puts those zero bytes back on the right, the high end in
 *     little-endian layout, giving exactly 32 bytes.
 *   - UPPER means ASCII a-z only (AzerothCore Utf8ToUpperOnlyLatin).
 *     PHP strtoupper() does exactly that and leaves UTF-8 multibyte
 *     sequences untouched. Do NOT use mb_strtoupper(): it would also
 *     uppercase non-ASCII letters and produce a different verifier.
 *
 * Requires ext-gmp (extension=gmp). sha1(..., true) returns raw bytes;
 * the hex form must never be fed into h2.
 */
final class Srp6Verifier
{
    private const G = 7;

    // AzerothCore SRP6.cpp:27 (integer value, most-significant hex first).
    private const N_HEX = '894B645E89E1535BBDAD5B8B290650530801B18EBFBF5E8FAB3C82872A3E9BB7';

    private const SALT_LENGTH = 32;
    private const VERIFIER_LENGTH = 32;

    public static function calculateVerifier(string $username, string $password, string $salt): string
    {
        if (strlen($salt) !== self::SALT_LENGTH) {
            throw new InvalidArgumentException('salt must be 32 raw bytes');
        }

        $h1 = sha1(self::upperOnlyLatin($username) . ':' . self::upperOnlyLatin($password), true);
        $h2 = sha1($salt . $h1, true);

        $h2Int = gmp_import($h2, 1, GMP_LSW_FIRST);
        $verifierInt = gmp_powm(gmp_init(self::G), $h2Int, gmp_init(self::N_HEX, 16));

        $bytes = gmp_export($verifierInt, 1, GMP_LSW_FIRST);

        return str_pad($bytes, self::VERIFIER_LENGTH, "\x00", STR_PAD_RIGHT);
    }

    public static function verify(string $username, string $candidatePassword, string $salt, string $verifier): bool
    {
        if (strlen($salt) !== self::SALT_LENGTH || strlen($verifier) !== self::VERIFIER_LENGTH) {
            return false;
        }

        $recomputed = self::calculateVerifier($username, $candidatePassword, $salt);

        return hash_equals($verifier, $recomputed);
    }

    /** @return array{salt: string, verifier: string} raw 32-byte strings */
    public static function makeRegistrationData(string $username, string $password): array
    {
        $salt = random_bytes(self::SALT_LENGTH);

        return [
            'salt' => $salt,
            'verifier' => self::calculateVerifier($username, $password, $salt),
        ];
    }

    private static function upperOnlyLatin(string $value): string
    {
        return strtoupper($value);
    }
}

// Self-test main. Runs only when this file is the CLI entry point:
//   php Srp6Verifier.php
if (PHP_SAPI === 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    // Expected verifiers: real output of srp6_vectors.py (2026-12-15).
    // Verifier hex here is the stored little-endian byte order.
    $vectors = [
        [
            'label' => 'vector 1: mixed-case inputs, sequential salt',
            'username' => 'TestUser',
            'password' => 'Pass1234',
            'salt_hex' => '000102030405060708090a0b0c0d0e0f101112131415161718191a1b1c1d1e1f',
            'verifier_hex' => '66a2e07455b158da896b774346962c90ff29cfdf14ccbb42f7db13e8f8bbf121',
        ],
        [
            'label' => 'vector 2: lowercase inputs prove uppercasing, 0xff salt',
            'username' => 'player_one',
            'password' => 'hunter2',
            'salt_hex' => 'ffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffff',
            'verifier_hex' => 'c1c0cf7fc376644481ec0afb8579d1e8cf4b5d9d889ed9afd855bea2dab62e33',
        ],
        [
            'label' => 'vector 3: symbol in password, alternating salt',
            'username' => 'admin',
            'password' => 'S3cret!Pass',
            'salt_hex' => 'a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5',
            'verifier_hex' => 'abb4e867c479c67d32a5f373993310725c322a84b79c05f879604f3f17c36027',
        ],
    ];

    $failures = 0;
    foreach ($vectors as $vector) {
        $salt = (string) hex2bin($vector['salt_hex']);
        $expected = (string) hex2bin($vector['verifier_hex']);
        $actual = Srp6Verifier::calculateVerifier($vector['username'], $vector['password'], $salt);

        echo $vector['label'], "\n";
        echo '  salt hex (raw bytes)    = ', $vector['salt_hex'], "\n";
        echo '  verifier LE bytes hex   = ', bin2hex($actual), "  (store this)\n";
        echo '  expected (Python spike) = ', $vector['verifier_hex'], "\n";

        $checks = [
            'matches Python vector' => hash_equals($expected, $actual),
            'verify(correct password)' => Srp6Verifier::verify($vector['username'], $vector['password'], $salt, $actual),
            'verify(lowercase user+pass)' => Srp6Verifier::verify(strtolower($vector['username']), strtolower($vector['password']), $salt, $actual),
            'verify(wrong password) is false' => !Srp6Verifier::verify($vector['username'], $vector['password'] . 'X', $salt, $actual),
            'verify(wrong username) is false' => !Srp6Verifier::verify('WrongUser', $vector['password'], $salt, $actual),
        ];
        foreach ($checks as $name => $ok) {
            echo '  [', $ok ? 'PASS' : 'FAIL', '] ', $name, "\n";
            $failures += $ok ? 0 : 1;
        }
    }

    echo $failures === 0 ? "\nRESULT: ALL PASS\n" : "\nRESULT: {$failures} FAILURE(S)\n";
    exit($failures === 0 ? 0 : 1);
}
