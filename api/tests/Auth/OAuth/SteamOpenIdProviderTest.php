<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth\OAuth;

use App\Auth\OAuth\OAuthExchangeException;
use App\Auth\OAuth\SteamOpenIdProvider;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SteamOpenIdProviderTest extends TestCase
{
    private const string REALM = 'https://cms.example.test';

    private const string RETURN_TO = 'https://cms.example.test/auth/oauth/steam/callback';

    private const string STEAM_ID = '76561198000000000';

    public function testNameIsSteam(): void
    {
        self::assertSame('steam', $this->makeProvider()->name());
    }

    public function testAuthorizationUrlCarriesOpenIdCheckidSetupParameters(): void
    {
        $url = $this->makeProvider()->authorizationUrl('state-xyz');
        $parameters = $this->rawQueryParameters($url);

        self::assertStringStartsWith('https://steamcommunity.com/openid/login?', $url);
        self::assertSame('http://specs.openid.net/auth/2.0', $parameters['openid.ns']);
        self::assertSame('checkid_setup', $parameters['openid.mode']);
        self::assertSame(self::REALM, $parameters['openid.realm']);
        self::assertSame('http://specs.openid.net/auth/2.0/identifier_select', $parameters['openid.identity']);
        self::assertSame('http://specs.openid.net/auth/2.0/identifier_select', $parameters['openid.claimed_id']);
        self::assertSame(self::RETURN_TO . '?state=state-xyz', $parameters['openid.return_to']);
    }

    public function testAuthorizationUrlAppendsStateWithAmpersandWhenReturnToHasQuery(): void
    {
        $provider = new SteamOpenIdProvider(
            self::REALM,
            self::RETURN_TO . '?from=login-page',
            static fn (string $url, array $fields): ?string => null,
        );

        $parameters = $this->rawQueryParameters($provider->authorizationUrl('state-xyz'));

        self::assertSame(self::RETURN_TO . '?from=login-page&state=state-xyz', $parameters['openid.return_to']);
    }

    public function testAuthorizationUrlDoesNotDuplicateStateAlreadyOnReturnTo(): void
    {
        $provider = new SteamOpenIdProvider(
            self::REALM,
            self::RETURN_TO . '?state=already-there',
            static fn (string $url, array $fields): ?string => null,
        );

        $parameters = $this->rawQueryParameters($provider->authorizationUrl('state-xyz'));

        self::assertSame(self::RETURN_TO . '?state=already-there', $parameters['openid.return_to']);
    }

    /**
     * @param array<string, string> $invalidValues
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidConfigValues')]
    public function testConstructorRejectsEmptyOrUnparseableConfig(array $invalidValues): void
    {
        try {
            new SteamOpenIdProvider(
                $invalidValues['realm'],
                $invalidValues['returnTo'],
                static fn (string $url, array $fields): ?string => null,
            );
            self::fail('Invalid Steam OpenID config must be rejected at construction time.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Steam OpenID realm and return URL must be configured.', $exception->getMessage());
        }
    }

    /**
     * @return array<string, array{invalidValues: array{realm: string, returnTo: string}}>
     */
    public static function invalidConfigValues(): array
    {
        return [
            'empty realm' => ['invalidValues' => ['realm' => '', 'returnTo' => self::RETURN_TO]],
            'blank return URL' => ['invalidValues' => ['realm' => self::REALM, 'returnTo' => '  ']],
            'unparseable realm' => ['invalidValues' => ['realm' => 'not a url', 'returnTo' => self::RETURN_TO]],
            'relative return URL' => ['invalidValues' => ['realm' => self::REALM, 'returnTo' => '/auth/oauth/steam/callback']],
        ];
    }

    public function testExchangeCodeAlwaysThrowsAssertionVerificationMessage(): void
    {
        try {
            $this->makeProvider()->exchangeCode('https://steamcommunity.com/openid/id/' . self::STEAM_ID);
            self::fail('Steam has no code flow, so exchangeCode must always throw.');
        } catch (OAuthExchangeException $exception) {
            self::assertSame('Steam requires assertion verification.', $exception->getMessage());
        }
    }

    public function testVerifyAssertionPostsSignedFieldsBackAndReturnsSteamProfile(): void
    {
        $seenUrl = null;
        $seenFields = [];
        $provider = new SteamOpenIdProvider(
            self::REALM,
            self::RETURN_TO,
            function (string $url, array $fields) use (&$seenUrl, &$seenFields): string {
                $seenUrl = $url;
                $seenFields = $fields;

                return "ns:http://specs.openid.net/auth/2.0\nis_valid:true\n";
            },
        );

        $profile = $provider->verifyAssertion($this->assertionParams());

        self::assertSame('https://steamcommunity.com/openid/login', $seenUrl);
        self::assertSame('check_authentication', $seenFields['openid.mode']);
        self::assertSame('https://steamcommunity.com/openid/id/' . self::STEAM_ID, $seenFields['openid.claimed_id']);
        self::assertSame('https://steamcommunity.com/openid/id/' . self::STEAM_ID, $seenFields['openid.identity']);
        self::assertSame('op_endpoint,claimed_id,identity,return_to,response_nonce', $seenFields['openid.signed']);
        self::assertSame('fake-signature', $seenFields['openid.sig']);
        self::assertSame('assoc-handle-1', $seenFields['openid.assoc_handle']);
        self::assertSame(self::STEAM_ID, $profile->providerUserId);
        self::assertNull($profile->email);
        self::assertNull($profile->displayName);
    }

    public function testVerifyAssertionAcceptsUnderscoreMangledFieldNames(): void
    {
        $provider = new SteamOpenIdProvider(
            self::REALM,
            self::RETURN_TO,
            static fn (string $url, array $fields): string => "ns:http://specs.openid.net/auth/2.0\nis_valid:true\n",
        );

        $params = [];
        foreach ($this->assertionParams() as $key => $value) {
            $params[str_replace('.', '_', $key)] = $value;
        }

        $profile = $provider->verifyAssertion($params);

        self::assertSame(self::STEAM_ID, $profile->providerUserId);
    }

    public function testVerifyAssertionRejectsInvalidAnswerFromSteam(): void
    {
        $provider = new SteamOpenIdProvider(
            self::REALM,
            self::RETURN_TO,
            static fn (string $url, array $fields): string => "ns:http://specs.openid.net/auth/2.0\nis_valid:false\n",
        );

        $this->expectFixedExchangeFailure($provider);
    }

    public function testVerifyAssertionRejectsResponseWithoutIsValid(): void
    {
        $provider = new SteamOpenIdProvider(
            self::REALM,
            self::RETURN_TO,
            static fn (string $url, array $fields): string => "ns:http://specs.openid.net/auth/2.0\n",
        );

        $this->expectFixedExchangeFailure($provider);
    }

    public function testVerifyAssertionRejectsNullTransportResultWithFixedMessage(): void
    {
        $provider = new SteamOpenIdProvider(
            self::REALM,
            self::RETURN_TO,
            static fn (string $url, array $fields): ?string => null,
        );

        $this->expectFixedExchangeFailure($provider);
    }

    public function testVerifyAssertionHidesTransportExceptionDetails(): void
    {
        $provider = new SteamOpenIdProvider(
            self::REALM,
            self::RETURN_TO,
            static function (string $url, array $fields): ?string {
                throw new RuntimeException('provider said no with secret detail');
            },
        );

        $this->expectFixedExchangeFailure($provider);
    }

    public function testVerifyAssertionRejectsMalformedClaimedIdBeforeAnyTransportCall(): void
    {
        $transportCalls = 0;
        $provider = new SteamOpenIdProvider(
            self::REALM,
            self::RETURN_TO,
            function (string $url, array $fields) use (&$transportCalls): string {
                $transportCalls++;

                return "is_valid:true\n";
            },
        );
        $params = $this->assertionParams();
        $params['openid.claimed_id'] = 'https://steamcommunity.com/openid/id/12345';
        $params['openid.identity'] = $params['openid.claimed_id'];

        try {
            $provider->verifyAssertion($params);
            self::fail('A malformed claimed_id must be rejected.');
        } catch (OAuthExchangeException $exception) {
            self::assertSame('OAuth exchange failed.', $exception->getMessage());
        }

        self::assertSame(0, $transportCalls, 'A malformed claimed_id must fail before any network call.');
    }

    public function testVerifyAssertionRejectsIdentityThatDiffersFromClaimedId(): void
    {
        $provider = $this->makeProvider();
        $params = $this->assertionParams();
        $params['openid.identity'] = 'https://steamcommunity.com/openid/id/76561198000000001';

        try {
            $provider->verifyAssertion($params);
            self::fail('An identity differing from the claimed_id must be rejected.');
        } catch (OAuthExchangeException $exception) {
            self::assertSame('OAuth exchange failed.', $exception->getMessage());
        }
    }

    public function testVerifyAssertionRejectsMissingClaimedId(): void
    {
        $provider = $this->makeProvider();
        $params = $this->assertionParams();
        unset($params['openid.claimed_id'], $params['openid.identity']);

        try {
            $provider->verifyAssertion($params);
            self::fail('A missing claimed_id must be rejected.');
        } catch (OAuthExchangeException $exception) {
            self::assertSame('OAuth exchange failed.', $exception->getMessage());
        }
    }

    public function testVerifyAssertionRejectsReturnToForAnotherRelyingPartyBeforeTransport(): void
    {
        $transportCalls = 0;
        $provider = new SteamOpenIdProvider(
            self::REALM,
            self::RETURN_TO,
            function (string $url, array $fields) use (&$transportCalls): string {
                $transportCalls++;

                return "ns:http://specs.openid.net/auth/2.0\nis_valid:true\n";
            },
        );
        $params = $this->assertionParams();
        $params['openid.return_to'] = 'https://another-relying-party.example/auth/callback';

        try {
            $provider->verifyAssertion($params);
            self::fail('An assertion minted for another relying party must be rejected.');
        } catch (OAuthExchangeException $exception) {
            self::assertSame('OAuth exchange failed.', $exception->getMessage());
        }

        self::assertSame(0, $transportCalls, 'A foreign return_to must fail before any network call.');
    }

    public function testVerifyAssertionRejectsReturnToThatOnlySharesThePrefix(): void
    {
        $provider = $this->makeProvider();
        $params = $this->assertionParams();
        $params['openid.return_to'] = self::RETURN_TO . '-evil?state=abc';

        $this->expectFixedExchangeFailure($provider, $params);
    }

    public function testVerifyAssertionAcceptsReturnToCarryingTheStateQuery(): void
    {
        $provider = $this->makeProvider();
        $params = $this->assertionParams();
        $params['openid.return_to'] = self::RETURN_TO . '?state=state-xyz';

        $profile = $provider->verifyAssertion($params);

        self::assertSame(self::STEAM_ID, $profile->providerUserId);
    }

    private function makeProvider(): SteamOpenIdProvider
    {
        return new SteamOpenIdProvider(
            self::REALM,
            self::RETURN_TO,
            static fn (string $url, array $fields): string => "ns:http://specs.openid.net/auth/2.0\nis_valid:true\n",
        );
    }

    /**
     * @param null|array<string, string> $params
     */
    private function expectFixedExchangeFailure(SteamOpenIdProvider $provider, ?array $params = null): void
    {
        try {
            $provider->verifyAssertion($params ?? $this->assertionParams());
            self::fail('A failed verification must throw OAuthExchangeException.');
        } catch (OAuthExchangeException $exception) {
            self::assertSame('OAuth exchange failed.', $exception->getMessage());
            self::assertStringNotContainsString('secret detail', $exception->getMessage());
        }
    }

    /**
     * @return array<string, string>
     */
    private function assertionParams(): array
    {
        $claimedId = 'https://steamcommunity.com/openid/id/' . self::STEAM_ID;

        return [
            'openid.ns' => 'http://specs.openid.net/auth/2.0',
            'openid.mode' => 'id_res',
            'openid.op_endpoint' => 'https://steamcommunity.com/openid/login',
            'openid.claimed_id' => $claimedId,
            'openid.identity' => $claimedId,
            'openid.return_to' => self::RETURN_TO,
            'openid.response_nonce' => '2026-12-16T12:00:00Zfake-nonce',
            'openid.assoc_handle' => 'assoc-handle-1',
            'openid.signed' => 'op_endpoint,claimed_id,identity,return_to,response_nonce',
            'openid.sig' => 'fake-signature',
        ];
    }

    /**
     * parse_str turns dots in openid.* names into underscores,
     * so the raw query is split by hand to keep the real names.
     *
     * @return array<string, string>
     */
    private function rawQueryParameters(string $url): array
    {
        $query = parse_url($url, PHP_URL_QUERY);
        self::assertIsString($query);

        $parameters = [];
        foreach (explode('&', $query) as $pair) {
            $parts = explode('=', $pair, 2);
            $parameters[urldecode($parts[0])] = urldecode($parts[1] ?? '');
        }

        return $parameters;
    }
}
