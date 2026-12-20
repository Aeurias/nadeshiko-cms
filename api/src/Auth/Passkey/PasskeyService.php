<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth\Passkey;

use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use Throwable;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialRequestOptions;

/**
 * WebAuthn ceremonies: register a passkey and sign in with one.
 *
 * All cryptography lives in web-auth/webauthn-lib 5.3, which is
 * stateless: there is no Server facade and no repository interface to
 * adapt to. PasskeyCeremonyValidators owns the library wiring,
 * PasskeyOptionsBuilder the option and credential shapes, and
 * PasskeyChallengeIssuer the single-use challenge lifecycle. This
 * service keeps the ceremony flow and the account-binding checks.
 *
 * Challenge mapping: issuing options mints 32 random bytes, stores
 * them via PasskeyChallengeRepositoryInterface with the ceremony
 * purpose, and places the raw bytes in the options. Finishing consumes
 * by the challenge inside clientDataJSON (purpose-scoped,
 * expiry-checked, delete on consume) and rebuilds the identical
 * options object around the consumed challenge, so the library
 * challenge step compares the presented value against the stored one.
 * Consumption happens before signature validation, so a failed
 * ceremony also burns its challenge.
 *
 * Every rejection raises PasskeyVerificationException with one fixed
 * message; callers cannot tell a malformed payload from a bad
 * signature. Full finish-ceremony verification (registrationFinish /
 * authenticationFinish against a real or virtual authenticator) is
 * UNVERIFIED until the browser pass with a virtual authenticator;
 * options generation and challenge persistence are covered by unit
 * tests.
 */
final class PasskeyService
{
    public const string PURPOSE_REGISTRATION = 'registration';

    public const string PURPOSE_AUTHENTICATION = 'authentication';

    public const int CHALLENGE_TTL_SECONDS = PasskeyChallengeIssuer::TTL_SECONDS;

    public const int CHALLENGE_BYTES = PasskeyChallengeIssuer::CHALLENGE_BYTES;

    public const int TIMEOUT_MS = PasskeyOptionsBuilder::TIMEOUT_MS;

    /** @var Closure(): DateTimeImmutable */
    private readonly Closure $clock;

    private readonly PasskeyCeremonyValidators $ceremonies;

    private readonly PasskeyChallengeIssuer $challengeIssuer;

    private readonly PasskeyOptionsBuilder $options;

    /**
     * @param Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private readonly PasskeyCredentialRepositoryInterface $credentials,
        private readonly PasskeyChallengeRepositoryInterface $challenges,
        Closure $clock,
        private readonly string $rpId,
        string $rpName,
        string $origin,
    ) {
        if ($rpId === '') {
            throw new InvalidArgumentException('Passkey relying party id must not be empty.');
        }

        if ($rpName === '') {
            throw new InvalidArgumentException('Passkey relying party name must not be empty.');
        }

        if ($origin === '') {
            throw new InvalidArgumentException('Passkey origin must not be empty.');
        }

        $this->clock = $clock;
        $this->ceremonies = PasskeyCeremonyValidators::forOrigin($origin);
        $this->challengeIssuer = new PasskeyChallengeIssuer($challenges, $clock);
        $this->options = new PasskeyOptionsBuilder($credentials, $rpId, $rpName);
    }

    public function registrationOptions(int $accountId, string $username): PublicKeyCredentialCreationOptions
    {
        $this->assertRegistrationInputs($accountId, $username);

        $challenge = $this->challengeIssuer->issue($accountId, self::PURPOSE_REGISTRATION);

        return $this->options->creationOptions($accountId, $username, $challenge);
    }

    /**
     * Verify a registration response and store the credential. Returns
     * the new passkey_credentials row id. The consumed challenge must
     * belong to $accountId: a challenge minted for one account can
     * never register a credential on another, even for the same
     * signed-in browser session.
     *
     * @param array<string, mixed> $clientData Browser PublicKeyCredential JSON (id, rawId, type, response).
     */
    public function registrationFinish(int $accountId, string $username, array $clientData): int
    {
        $this->assertRegistrationInputs($accountId, $username);

        try {
            $publicKeyCredential = $this->denormalize($clientData);
            $response = $publicKeyCredential->response;
            if (!$response instanceof AuthenticatorAttestationResponse) {
                throw new PasskeyVerificationException();
            }

            $consumed = $this->challenges->consume(
                $response->clientDataJSON->challenge,
                self::PURPOSE_REGISTRATION,
                $this->now(),
            );
            if ($consumed === null || $consumed->accountId !== $accountId) {
                throw new PasskeyVerificationException();
            }

            $options = $this->options->creationOptions($accountId, $username, $consumed->challenge);
            $credentialRecord = $this->ceremonies->attestation->check(
                $response,
                $options,
                $this->rpId,
            );

            return $this->credentials->create(
                $accountId,
                $credentialRecord->publicKeyCredentialId,
                $credentialRecord->credentialPublicKey,
                $credentialRecord->counter,
                array_values($credentialRecord->transports),
                null,
                $this->now(),
            );
        } catch (PasskeyVerificationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new PasskeyVerificationException($exception);
        }
    }

    public function authenticationOptions(): PublicKeyCredentialRequestOptions
    {
        $challenge = $this->challengeIssuer->issue(null, self::PURPOSE_AUTHENTICATION);

        return $this->options->requestOptions($challenge);
    }

    /**
     * Verify an authentication response and return the account id from
     * the stored credential row. The assertion runs against that stored
     * row (public key, counter, transports, user handle), and the
     * validated counter from the response is written back with the use
     * timestamp. Any failure, including an unknown credential id,
     * raises the fixed-message exception.
     *
     * @param array<string, mixed> $clientData Browser PublicKeyCredential JSON (id, rawId, type, response).
     */
    public function authenticationFinish(array $clientData): int
    {
        try {
            $publicKeyCredential = $this->denormalize($clientData);
            $response = $publicKeyCredential->response;
            if (!$response instanceof AuthenticatorAssertionResponse) {
                throw new PasskeyVerificationException();
            }

            $consumed = $this->challenges->consume(
                $response->clientDataJSON->challenge,
                self::PURPOSE_AUTHENTICATION,
                $this->now(),
            );
            if ($consumed === null) {
                throw new PasskeyVerificationException();
            }

            $stored = $this->credentials->findByCredentialId($publicKeyCredential->rawId);
            if ($stored === null) {
                throw new PasskeyVerificationException();
            }

            $validated = $this->ceremonies->assertion->check(
                $this->options->storedCredentialRecord($stored),
                $response,
                $this->options->requestOptions($consumed->challenge),
                $this->rpId,
                $response->userHandle,
            );

            $this->credentials->touchSignCount(
                $stored->credentialId,
                $validated->counter,
                $this->now(),
            );

            return $stored->accountId;
        } catch (PasskeyVerificationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new PasskeyVerificationException($exception);
        }
    }

    private function assertRegistrationInputs(int $accountId, string $username): void
    {
        if ($accountId < 1) {
            throw new InvalidArgumentException('Passkey account id must be positive.');
        }

        if ($username === '') {
            throw new InvalidArgumentException('Passkey username must not be empty.');
        }
    }

    /**
     * @param array<string, mixed> $clientData
     */
    private function denormalize(array $clientData): PublicKeyCredential
    {
        return $this->ceremonies->serializer->denormalize($clientData, PublicKeyCredential::class, 'json');
    }

    private function now(): DateTimeImmutable
    {
        return ($this->clock)();
    }
}
