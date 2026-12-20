<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth\OAuth;

use App\Auth\OAuth\OAuthExchangeException;
use App\Auth\SecurityEventType;

final class OAuthCallbackFailureTest extends OAuthHandlerTestCase
{
    public function testCallbackWithMismatchedStateFailsGenericallyWithoutExchangeOrSession(): void
    {
        $this->buildScenario();
        $this->identities->linkAccount('google', 'sub-123', 42, 'user@example.com');

        $response = $this->callbackRequest('google', 'query-state', 'code-abc', 'cookie-state');

        $this->assertGenericFailure($response);
        self::assertSame(0, $this->provider->exchangeCalls, 'State must be verified before any exchange.');
        self::assertSame(0, $this->sessionRepository->count());
    }

    public function testCallbackWithUnverifiableStateFailsGenerically(): void
    {
        $this->buildScenario();
        $this->identities->linkAccount('google', 'sub-123', 42, 'user@example.com');
        $state = $this->states->issue();
        $tampered = $state;
        $tampered[strlen($tampered) - 1] = $tampered[strlen($tampered) - 1] === '0' ? '1' : '0';

        $response = $this->callbackRequest('google', $tampered, 'code-abc', $tampered);

        $this->assertGenericFailure($response);
        self::assertSame(0, $this->provider->exchangeCalls);
        self::assertSame(0, $this->sessionRepository->count());
    }

    public function testCallbackWithUnknownProviderFailsGenerically(): void
    {
        $this->buildScenario();

        $response = $this->callbackRequest('unknown', 'state', 'code-abc', 'state');

        $this->assertGenericFailure($response);
        self::assertSame(0, $this->sessionRepository->count());
    }

    public function testCallbackExchangeFailureFailsGenericallyWithoutSession(): void
    {
        $this->buildScenario();
        $this->identities->linkAccount('google', 'sub-123', 42, 'user@example.com');
        $this->provider->failure = new OAuthExchangeException('OAuth exchange failed.');

        $response = $this->callbackRequestWithValidState('google', 'code-abc');

        $this->assertGenericFailure($response);
        self::assertSame(1, $this->provider->exchangeCalls);
        self::assertSame('code-abc', $this->provider->lastCode);
        self::assertSame(0, $this->sessionRepository->count());
        self::assertCount(1, $this->securityEvents->recorded);
        self::assertSame(SecurityEventType::LoginFailure, $this->securityEvents->recorded[0]['type']);
        self::assertSame('oauth:google', $this->securityEvents->recorded[0]['authMethod']);
        self::assertNull($this->securityEvents->recorded[0]['accountId']);
    }

    public function testCallbackFailureStillAnswersGenericallyWhenEventStorageFails(): void
    {
        $this->buildScenario();
        $this->securityEvents->fail = true;
        $this->provider->failure = new OAuthExchangeException('OAuth exchange failed.');

        $response = $this->callbackRequestWithValidState('google', 'code-abc');

        $this->assertGenericFailure($response);
        self::assertSame(0, $this->sessionRepository->count());
    }

    public function testCallbackWithUnlinkedIdentityFailsGenericallyAndCreatesNothing(): void
    {
        $this->buildScenario();

        $response = $this->callbackRequestWithValidState('google', 'code-abc');

        $this->assertGenericFailure($response);
        self::assertSame(0, $this->sessionRepository->count());
        self::assertNull(
            $this->identities->findByProvider('google', 'sub-123'),
            'An unlinked provider identity must not be auto-created or matched by email.',
        );
        self::assertCount(1, $this->securityEvents->recorded);
        self::assertSame(SecurityEventType::LoginFailure, $this->securityEvents->recorded[0]['type']);
        self::assertSame('oauth:google', $this->securityEvents->recorded[0]['authMethod']);
    }
}
