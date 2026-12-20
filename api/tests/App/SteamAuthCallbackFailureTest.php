<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

final class SteamAuthCallbackFailureTest extends SteamAuthTestCase
{
    public function testCallbackWithMismatchedStateFailsGenericallyWithoutVerifyOrSession(): void
    {
        $this->buildScenario();
        $this->identities->linkAccount('steam', self::STEAM_ID, 42, null);

        $response = $this->callbackRequest('query-state', 'cookie-state');

        $this->assertGenericFailure($response);
        self::assertSame(0, $this->transportCalls, 'State must be verified before any Steam verification call.');
        self::assertSame(0, $this->sessionRepository->count());
    }

    public function testCallbackWithAStateThatDoesNotMatchTheSignedReturnToFailsGenerically(): void
    {
        // Regression: a captured assertion could be redeemed in another
        // browser by pairing it with that browser's own state cookie,
        // because only the outer state was compared.
        $this->buildScenario();
        $this->identities->linkAccount('steam', self::STEAM_ID, 42, null);
        $cookieState = $this->states->issue();
        $otherState = $this->states->issue();

        $response = $this->callbackRequest($otherState, $cookieState);

        $this->assertGenericFailure($response);
        self::assertSame(0, $this->transportCalls, 'The signed return_to state must be checked before Steam verification.');
        self::assertSame(0, $this->sessionRepository->count());
    }

    public function testCallbackWithUnverifiableStateFailsGenerically(): void
    {
        $this->buildScenario();
        $this->identities->linkAccount('steam', self::STEAM_ID, 42, null);
        $state = $this->states->issue();
        $tampered = $state;
        $tampered[strlen($tampered) - 1] = $tampered[strlen($tampered) - 1] === '0' ? '1' : '0';

        $response = $this->callbackRequest($tampered, $tampered);

        $this->assertGenericFailure($response);
        self::assertSame(0, $this->transportCalls);
        self::assertSame(0, $this->sessionRepository->count());
    }

    public function testCallbackWithRejectedAssertionFailsGenericallyWithoutSession(): void
    {
        $this->buildScenario();
        $this->identities->linkAccount('steam', self::STEAM_ID, 42, null);
        $this->transportBody = "ns:http://specs.openid.net/auth/2.0\nis_valid:false\n";

        $response = $this->callbackRequestWithValidState();

        $this->assertGenericFailure($response);
        self::assertSame(1, $this->transportCalls);
        self::assertSame('check_authentication', $this->lastTransportFields['openid.mode']);
        self::assertSame(0, $this->sessionRepository->count());
    }

    public function testCallbackWithUnlinkedIdentityFailsGenericallyAndCreatesNothing(): void
    {
        $this->buildScenario();

        $response = $this->callbackRequestWithValidState();

        $this->assertGenericFailure($response);
        self::assertSame(1, $this->transportCalls);
        self::assertSame(0, $this->sessionRepository->count());
        self::assertNull(
            $this->identities->findByProvider('steam', self::STEAM_ID),
            'An unlinked Steam identity must not be auto-created.',
        );
        self::assertSame([], $this->securityEvents->recorded);
    }
}
