<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Account;

final class DataExportShapeTest extends DataExportTestCase
{
    public function testExportContainsAccountDataWithoutSecrets(): void
    {
        $this->seedAllStores();

        $export = $this->makeService()->export(42);
        $json = json_encode($export, JSON_THROW_ON_ERROR);

        self::assertSame('PlayerOne', $export['account']['username']);
        self::assertSame('player@example.com', $export['cms_account']['email']);
        self::assertSame(
            ['created_at', 'last_activity_at', 'idle_expires_at', 'absolute_expires_at', 'ip_address', 'user_agent', 'auth_method', 'claim_restricted'],
            array_keys($export['sessions'][0]),
        );
        self::assertSame('login_success', $export['security_events'][0]['type']);
        self::assertSame('google', $export['oauth_identities'][0]['provider']);
        self::assertArrayNotHasKey('public_key_cose', $export['passkey_credentials'][0]);
        self::assertSame('SECRET-COSE-KEY', $this->passkeys->lastCoseKey);
        self::assertStringNotContainsString('SECRET-COSE-KEY', $json);
        self::assertStringNotContainsString('"salt"', $json);
        self::assertStringNotContainsString('"verifier"', $json);
        self::assertStringNotContainsString('"token_hash"', $json);
        self::assertStringNotContainsString('"csrf_hash"', $json);

        $account = $this->accounts->findById(42);
        self::assertNotNull($account);
        self::assertStringNotContainsString(bin2hex($account->salt), $json);
        self::assertStringNotContainsString(bin2hex($account->verifier), $json);
    }
}
