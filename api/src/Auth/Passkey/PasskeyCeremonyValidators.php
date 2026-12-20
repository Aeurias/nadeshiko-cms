<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth\Passkey;

use Cose\Algorithm\Manager as AlgorithmManager;
use Cose\Algorithm\Signature\ECDSA\ES256;
use Cose\Algorithm\Signature\RSA\RS256;
use LogicException;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Webauthn\AttestationStatement\AndroidKeyAttestationStatementSupport;
use Webauthn\AttestationStatement\AppleAttestationStatementSupport;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\FidoU2FAttestationStatementSupport;
use Webauthn\AttestationStatement\PackedAttestationStatementSupport;
use Webauthn\AttestationStatement\TPMAttestationStatementSupport;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\Denormalizer\WebauthnSerializerFactory;

/**
 * WebAuthn ceremony plumbing built around one relying party origin.
 *
 * The serializers and validators are stateless library objects: the
 * origin allow-list and the supported attestation statements are the
 * only configuration. PasskeyService owns challenge and credential
 * persistence; this class owns only the library wiring.
 */
final class PasskeyCeremonyValidators
{
    public function __construct(
        public readonly DenormalizerInterface $serializer,
        public readonly AuthenticatorAttestationResponseValidator $attestation,
        public readonly AuthenticatorAssertionResponseValidator $assertion,
    ) {
    }

    public static function forOrigin(string $origin): self
    {
        $algorithmManager = AlgorithmManager::create()->add(ES256::create(), RS256::create());
        $attestationManager = new AttestationStatementSupportManager([
            new PackedAttestationStatementSupport($algorithmManager),
            new FidoU2FAttestationStatementSupport(),
            new AndroidKeyAttestationStatementSupport(),
            new AppleAttestationStatementSupport(),
            new TPMAttestationStatementSupport(),
        ]);

        $managerFactory = new CeremonyStepManagerFactory();
        $managerFactory->setAttestationStatementSupportManager($attestationManager);
        $managerFactory->setAllowedOrigins([$origin]);

        $serializer = (new WebauthnSerializerFactory($attestationManager))->create();
        if (!$serializer instanceof DenormalizerInterface) {
            throw new LogicException('The WebAuthn serializer must be denormalizable.');
        }

        return new self(
            $serializer,
            new AuthenticatorAttestationResponseValidator($managerFactory->creationCeremony()),
            new AuthenticatorAssertionResponseValidator($managerFactory->requestCeremony()),
        );
    }
}
