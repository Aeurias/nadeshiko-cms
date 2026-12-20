<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth\Passkey;

use App\Auth\Passkey\PasskeyService;
use App\Auth\Passkey\PasskeyVerificationException;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialRequestOptions;

/**
 * Options-generation proof for PasskeyService over in-memory
 * fake repositories.
 *
 * UNVERIFIED: the finish ceremonies (registrationFinish and
 * authenticationFinish against a real attestation/assertion)
 * need a browser virtual authenticator, so they are not
 * faked here. The finish tests below cover only the
 * rejection path that needs no authenticator: a malformed
 * payload fails with the one fixed exception message before
 * any challenge is consumed. Crypto must not be stubbed to
 * make these tests pass.
 */
final class PasskeyServiceTest extends TestCase
{
    private FakePasskeyCredentialRepository $credentials;

    private FakePasskeyChallengeRepository $challenges;

    private DateTimeImmutable $now;

    private PasskeyService $service;

    protected function setUp(): void
    {
        $this->credentials = new FakePasskeyCredentialRepository();
        $this->challenges = new FakePasskeyChallengeRepository();
        $this->now = new DateTimeImmutable('2026-09-03 12:00:00', new DateTimeZone('UTC'));
        $clock = fn (): DateTimeImmutable => $this->now;

        $this->service = new PasskeyService(
            $this->credentials,
            $this->challenges,
            $clock,
            'nadeshiko.cc',
            'Nadeshiko',
            'https://nadeshiko.cc',
        );
    }

    public function testRegistrationOptionsCarryRpUserAndAlgorithms(): void
    {
        $options = $this->service->registrationOptions(42, 'aeurias');

        self::assertSame('nadeshiko.cc', $options->rp->id);
        self::assertSame(pack('J', 42), $options->user->id);
        self::assertSame('aeurias', $options->user->name);
        self::assertSame('aeurias', $options->user->displayName);
        self::assertSame(PasskeyService::CHALLENGE_BYTES, strlen($options->challenge));
        self::assertSame(
            PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
            $options->attestation,
        );
        self::assertSame([], $options->excludeCredentials);

        $algorithms = array_map(
            static fn ($parameter): int => $parameter->alg,
            $options->pubKeyCredParams,
        );
        self::assertSame([-7, -257], $algorithms);

        self::assertNotNull($options->authenticatorSelection);
        self::assertSame(
            AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_REQUIRED,
            $options->authenticatorSelection->userVerification,
        );
        self::assertSame(
            AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_PREFERRED,
            $options->authenticatorSelection->residentKey,
        );
    }

    public function testRegistrationOptionsPersistChallengeForAccount(): void
    {
        $options = $this->service->registrationOptions(42, 'aeurias');

        self::assertCount(1, $this->challenges->records);
        $stored = $this->challenges->records[0];
        self::assertSame(42, $stored->accountId);
        self::assertSame(PasskeyService::PURPOSE_REGISTRATION, $stored->purpose);
        self::assertSame($options->challenge, $stored->challenge);
        self::assertSame(
            $this->now->modify('+300 seconds')->format('Y-m-d H:i:s'),
            $stored->expiresAt->format('Y-m-d H:i:s'),
        );
    }

    public function testRegistrationOptionsExcludeExistingCredentials(): void
    {
        $this->credentials->create(
            42,
            "existing-credential\x00bytes",
            'existing-key',
            0,
            ['internal'],
            'Phone',
            $this->now,
        );

        $options = $this->service->registrationOptions(42, 'aeurias');

        self::assertCount(1, $options->excludeCredentials);
        self::assertSame("existing-credential\x00bytes", $options->excludeCredentials[0]->id);
        self::assertSame(['internal'], $options->excludeCredentials[0]->transports);
    }

    public function testRegistrationOptionsRejectInvalidAccountAndUsername(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->service->registrationOptions(0, 'aeurias');
    }

    public function testAuthenticationOptionsAreDiscoverableAndPersistChallenge(): void
    {
        $options = $this->service->authenticationOptions();

        self::assertSame('nadeshiko.cc', $options->rpId);
        self::assertSame([], $options->allowCredentials);
        self::assertSame(
            PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_REQUIRED,
            $options->userVerification,
        );
        self::assertSame(PasskeyService::CHALLENGE_BYTES, strlen($options->challenge));

        self::assertCount(1, $this->challenges->records);
        $stored = $this->challenges->records[0];
        self::assertNull($stored->accountId);
        self::assertSame(PasskeyService::PURPOSE_AUTHENTICATION, $stored->purpose);
        self::assertSame($options->challenge, $stored->challenge);
    }

    public function testIssuingOptionsSweepsExpiredChallengesFirst(): void
    {
        $this->challenges->save(
            null,
            PasskeyService::PURPOSE_AUTHENTICATION,
            'expired-challenge',
            $this->now->modify('-1 second'),
        );
        $this->challenges->save(
            null,
            PasskeyService::PURPOSE_AUTHENTICATION,
            'live-challenge',
            $this->now->modify('+300 seconds'),
        );

        $this->service->authenticationOptions();

        $challenges = array_map(
            static fn ($record): string => $record->challenge,
            $this->challenges->records,
        );
        self::assertNotContains('expired-challenge', $challenges);
        self::assertContains('live-challenge', $challenges);
        self::assertCount(2, $this->challenges->records, 'The live challenge and the new one remain.');
    }

    public function testRegistrationFinishRejectsMalformedPayloadWithFixedMessage(): void
    {
        $this->service->registrationOptions(42, 'aeurias');

        try {
            $this->service->registrationFinish(42, 'aeurias', []);
            self::fail('A malformed registration payload must be rejected.');
        } catch (PasskeyVerificationException $exception) {
            self::assertSame('Passkey verification failed.', $exception->getMessage());
        }

        self::assertCount(1, $this->challenges->records, 'Malformed payloads fail before challenge consumption.');
        self::assertSame([], $this->credentials->records);
    }

    public function testAuthenticationFinishRejectsMalformedPayloadWithFixedMessage(): void
    {
        $this->service->authenticationOptions();

        try {
            $this->service->authenticationFinish(['id' => 'x']);
            self::fail('A malformed assertion payload must be rejected.');
        } catch (PasskeyVerificationException $exception) {
            self::assertSame('Passkey verification failed.', $exception->getMessage());
        }

        self::assertCount(1, $this->challenges->records, 'Malformed payloads fail before challenge consumption.');
    }

    public function testConstructorRejectsEmptyRpConfiguration(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new PasskeyService(
            $this->credentials,
            $this->challenges,
            fn (): DateTimeImmutable => $this->now,
            '',
            'Nadeshiko',
            'https://nadeshiko.cc',
        );
    }
}
