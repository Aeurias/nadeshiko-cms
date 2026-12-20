<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth\Passkey;

use Cose\Algorithms;
use Symfony\Component\Uid\Uuid;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CredentialRecord;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;
use Webauthn\TrustPath\EmptyTrustPath;

/**
 * Builds WebAuthn options and the credential record used for assertions.
 *
 * The user handle is pack('J', account id): a stable 8-byte account
 * binding the authenticator returns on discoverable sign-in. Existing
 * credentials are sent as excludeCredentials so the same authenticator
 * cannot register twice. Attestation conveyance is 'none': the server
 * verifies possession, not the authenticator model, and platform
 * passkeys mostly attest 'none' anyway.
 */
final class PasskeyOptionsBuilder
{
    public const int TIMEOUT_MS = 60000;

    private const string NIL_UUID = '00000000-0000-0000-0000-000000000000';

    public function __construct(
        private readonly PasskeyCredentialRepositoryInterface $credentials,
        private readonly string $rpId,
        private readonly string $rpName,
    ) {
    }

    public static function userHandle(int $accountId): string
    {
        return pack('J', $accountId);
    }

    public function creationOptions(
        int $accountId,
        string $username,
        string $challenge,
    ): PublicKeyCredentialCreationOptions {
        $excludeCredentials = [];
        foreach ($this->credentials->listForAccount($accountId) as $existing) {
            $excludeCredentials[] = PublicKeyCredentialDescriptor::create(
                PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY,
                $existing->credentialId,
                $existing->transports,
            );
        }

        return PublicKeyCredentialCreationOptions::create(
            rp: PublicKeyCredentialRpEntity::create($this->rpName, $this->rpId),
            user: PublicKeyCredentialUserEntity::create(
                $username,
                self::userHandle($accountId),
                $username,
            ),
            challenge: $challenge,
            pubKeyCredParams: [
                PublicKeyCredentialParameters::createPk(Algorithms::COSE_ALGORITHM_ES256),
                PublicKeyCredentialParameters::createPk(Algorithms::COSE_ALGORITHM_RS256),
            ],
            authenticatorSelection: new AuthenticatorSelectionCriteria(
                userVerification: AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_REQUIRED,
                residentKey: AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_PREFERRED,
            ),
            attestation: PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
            excludeCredentials: $excludeCredentials,
            timeout: self::TIMEOUT_MS,
        );
    }

    /**
     * Discoverable (usernameless) request options. An empty
     * allowCredentials list is what makes the credential discoverable;
     * user verification is required, matching registration.
     */
    public function requestOptions(string $challenge): PublicKeyCredentialRequestOptions
    {
        return PublicKeyCredentialRequestOptions::create(
            challenge: $challenge,
            rpId: $this->rpId,
            allowCredentials: [],
            userVerification: PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_REQUIRED,
            timeout: self::TIMEOUT_MS,
        );
    }

    public function storedCredentialRecord(PasskeyCredentialRecord $stored): CredentialRecord
    {
        return new CredentialRecord(
            publicKeyCredentialId: $stored->credentialId,
            type: PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY,
            transports: $stored->transports,
            attestationType: 'none',
            trustPath: EmptyTrustPath::create(),
            aaguid: Uuid::fromString(self::NIL_UUID),
            credentialPublicKey: $stored->publicKeyCose,
            userHandle: self::userHandle($stored->accountId),
            counter: $stored->signCount,
        );
    }
}
