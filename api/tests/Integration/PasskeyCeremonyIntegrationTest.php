<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\Passkey\PdoPasskeyChallengeRepository;
use App\Auth\Passkey\PdoPasskeyCredentialRepository;
use App\Auth\Passkey\PasskeyService;
use App\Database\ConnectionFactory;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use OpenSSLAsymmetricKey;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Proves the full passkey ceremonies (registration attestation
 * and authentication assertion) against MariaDB with a minimal
 * software authenticator: an ES256 keypair, a hand-built
 * `none` attestation object and DER assertion signatures.
 *
 * This proves the server-side ceremony cryptography end to end.
 * The browser JavaScript flow still needs a virtual-authenticator
 * pass in a real browser.
 *
 * Skipped unless RUN_DB_INTEGRATION=1.
 */
final class PasskeyCeremonyIntegrationTest extends TestCase
{
    private const string RP_ID = 'localhost';
    private const string ORIGIN = 'http://localhost:8910';

    public function testRegistrationAndAuthenticationCeremonies(): void
    {
        if (getenv('RUN_DB_INTEGRATION') !== '1') {
            self::markTestSkipped('Set RUN_DB_INTEGRATION=1 to run the database integration test.');
        }

        $this->applyLocalTestDatabaseDefaults();
        $pdo = ConnectionFactory::createCmsConnection();
        $this->applySchema($pdo);

        $credentials = new PdoPasskeyCredentialRepository($pdo);
        $challenges = new PdoPasskeyChallengeRepository($pdo);
        $service = new PasskeyService(
            $credentials,
            $challenges,
            static fn (): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC')),
            self::RP_ID,
            'Ceremony Proof',
            self::ORIGIN,
        );

        $accountId = random_int(1_000_000_000, 2_000_000_000);
        $username = 'ceremonyproof';
        $rowId = null;

        try {
            $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
            self::assertNotFalse($key);
            $details = openssl_pkey_get_details($key);
            self::assertNotFalse($details);
            $x = str_pad($details['ec']['x'], 32, "\x00", STR_PAD_LEFT);
            $y = str_pad($details['ec']['y'], 32, "\x00", STR_PAD_LEFT);
            $credentialId = random_bytes(32);

            $options = $service->registrationOptions($accountId, $username);
            $clientDataJson = json_encode([
                'type' => 'webauthn.create',
                'challenge' => self::b64url($options->challenge),
                'origin' => self::ORIGIN,
                'crossOrigin' => false,
            ], JSON_THROW_ON_ERROR);

            $coseKey = chr(0xa5) . self::cborInt(1) . self::cborInt(2) . self::cborInt(3) . self::cborInt(-7)
                . self::cborInt(-1) . self::cborInt(1) . self::cborInt(-2) . self::cborBytes($x)
                . self::cborInt(-3) . self::cborBytes($y);
            $authData = hash('sha256', self::RP_ID, true) . chr(0x45) . pack('N', 0) . str_repeat("\x00", 16)
                . pack('n', strlen($credentialId)) . $credentialId . $coseKey;
            $attestationObject = chr(0xa3) . self::cborText('fmt') . self::cborText('none')
                . self::cborText('attStmt') . chr(0xa0) . self::cborText('authData') . self::cborBytes($authData);

            $rowId = $service->registrationFinish($accountId, $username, [
                'id' => self::b64url($credentialId),
                'rawId' => self::b64url($credentialId),
                'type' => 'public-key',
                'response' => [
                    'attestationObject' => self::b64url($attestationObject),
                    'clientDataJSON' => self::b64url($clientDataJson),
                ],
            ]);
            self::assertGreaterThan(0, $rowId);

            $requestOptions = $service->authenticationOptions();
            $authClientDataJson = json_encode([
                'type' => 'webauthn.get',
                'challenge' => self::b64url($requestOptions->challenge),
                'origin' => self::ORIGIN,
                'crossOrigin' => false,
            ], JSON_THROW_ON_ERROR);

            $authenticatorData = hash('sha256', self::RP_ID, true) . chr(0x05) . pack('N', 1);
            $signed = $authenticatorData . hash('sha256', $authClientDataJson, true);
            self::assertTrue(openssl_sign($signed, $signature, $key, OPENSSL_ALGO_SHA256));

            $authenticatedId = $service->authenticationFinish([
                'id' => self::b64url($credentialId),
                'rawId' => self::b64url($credentialId),
                'type' => 'public-key',
                'response' => [
                    'authenticatorData' => self::b64url($authenticatorData),
                    'clientDataJSON' => self::b64url($authClientDataJson),
                    'signature' => self::b64url($signature),
                    'userHandle' => self::b64url(pack('J', $accountId)),
                ],
            ]);
            self::assertSame($accountId, $authenticatedId);
        } finally {
            if ($rowId !== null) {
                $credentials->delete($rowId, $accountId);
            }
        }
    }

    private function applyLocalTestDatabaseDefaults(): void
    {
        $defaults = [
            'DB_CMS_HOST' => 'db',
            'DB_CMS_PORT' => '3306',
            'DB_CMS_USER' => 'wow_cms_dev',
            'DB_CMS_PASS' => 'dev-only-change-me',
            'DB_CMS_NAME' => 'wow_cms',
        ];
        foreach ($defaults as $name => $value) {
            $current = getenv($name);
            if ($current === false || $current === '') {
                putenv($name . '=' . $value);
            }
        }
    }

    private function applySchema(PDO $pdo): void
    {
        $base = dirname(__DIR__, 2) . '/database/';
        foreach (['013_passkey_credentials.sql', '014_passkey_challenges.sql'] as $file) {
            $sql = file_get_contents($base . $file);
            self::assertNotFalse($sql);
            $pdo->exec($sql);
        }
    }

    private static function b64url(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    private static function cborHead(int $major, int $len): string
    {
        if ($major < 0 || $major > 7) {
            throw new InvalidArgumentException('CBOR major type out of range.');
        }

        $mt = $major << 5;
        if ($len < 24) {
            return chr(($mt | $len) & 0xFF);
        }
        if ($len < 256) {
            return chr($mt | 24) . chr($len);
        }
        if ($len < 65536) {
            return chr($mt | 25) . pack('n', $len);
        }

        return chr($mt | 26) . pack('N', $len);
    }

    private static function cborInt(int $v): string
    {
        return $v >= 0 ? self::cborHead(0, $v) : self::cborHead(1, -1 - $v);
    }

    private static function cborBytes(string $s): string
    {
        return self::cborHead(2, strlen($s)) . $s;
    }

    private static function cborText(string $s): string
    {
        return self::cborHead(3, strlen($s)) . $s;
    }
}
