<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use Cose\Algorithm\Manager as AlgorithmManager;
use Cose\Algorithm\Signature\ECDSA\ES256;
use Cose\Algorithm\Signature\RSA\RS256;
use Symfony\Component\Serializer\SerializerInterface;
use Webauthn\AttestationStatement\AndroidKeyAttestationStatementSupport;
use Webauthn\AttestationStatement\AppleAttestationStatementSupport;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\FidoU2FAttestationStatementSupport;
use Webauthn\AttestationStatement\PackedAttestationStatementSupport;
use Webauthn\AttestationStatement\TPMAttestationStatementSupport;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialRequestOptions;

/**
 * Serialises WebAuthn option objects to browser-ready arrays.
 *
 * PasskeyService returns library option objects, which are not
 * JsonSerializable, so they go through the same
 * WebauthnSerializerFactory the service denormalises browser JSON
 * with (base64url challenge and user handle included).
 */
final class PasskeyOptionsSerializer
{
    private readonly SerializerInterface $serializer;

    public function __construct()
    {
        $algorithmManager = AlgorithmManager::create()->add(ES256::create(), RS256::create());
        $attestationManager = new AttestationStatementSupportManager([
            new PackedAttestationStatementSupport($algorithmManager),
            new FidoU2FAttestationStatementSupport(),
            new AndroidKeyAttestationStatementSupport(),
            new AppleAttestationStatementSupport(),
            new TPMAttestationStatementSupport(),
        ]);
        $this->serializer = (new WebauthnSerializerFactory($attestationManager))->create();
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions $options): array
    {
        $decoded = json_decode($this->serializer->serialize($options, 'json'), true);

        return is_array($decoded) ? $decoded : [];
    }
}
