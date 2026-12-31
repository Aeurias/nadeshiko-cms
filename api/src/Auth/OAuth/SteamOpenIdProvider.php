<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth\OAuth;

use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * Steam has no OAuth code flow. The signed assertion in the query
 * proves nothing until Steam confirms it server-to-server.
 * Trusting the query alone lets any melt forge a SteamID64.
 * exchangeCode() always throws on purpose. SteamAuthHandler must
 * call verifyAssertion() with the full assertion. Transport is
 * injected: wiring owns the real POST, tests fake it.
 */
final class SteamOpenIdProvider implements OAuthProviderInterface
{
    public const string OPENID_ENDPOINT = 'https://steamcommunity.com/openid/login';

    private const string OPENID_NAMESPACE = 'http://specs.openid.net/auth/2.0';

    private const string IDENTIFIER_SELECT = 'http://specs.openid.net/auth/2.0/identifier_select';

    private readonly string $realm;

    private readonly string $returnTo;

    /**
     * @param Closure(string, array<string, string>): ?string $transport
     */
    public function __construct(
        string $realm,
        string $returnTo,
        private readonly Closure $transport,
    ) {
        $realm = trim($realm);
        $returnTo = trim($returnTo);

        if (!self::isAbsoluteHttpUrl($realm) || !self::isAbsoluteHttpUrl($returnTo)) {
            throw new InvalidArgumentException('Steam OpenID realm and return URL must be configured.');
        }

        $this->realm = $realm;
        $this->returnTo = $returnTo;
    }

    public function name(): string
    {
        return 'steam';
    }

    public function authorizationUrl(string $state, ?string $codeVerifier = null): string
    {
        $query = http_build_query([
            'openid.ns' => self::OPENID_NAMESPACE,
            'openid.mode' => 'checkid_setup',
            'openid.return_to' => $this->returnToWithState($state),
            'openid.realm' => $this->realm,
            'openid.identity' => self::IDENTIFIER_SELECT,
            'openid.claimed_id' => self::IDENTIFIER_SELECT,
        ]);

        return self::OPENID_ENDPOINT . '?' . $query;
    }

    public function exchangeCode(string $code, ?string $codeVerifier = null): OAuthUserProfile
    {
        throw new OAuthExchangeException('Steam requires assertion verification.');
    }

    /**
     * Direct verification, or it did not happen. claimed_id must
     * be a SteamID64 URL; identity must match it exactly. return_to
     * must be ours - Steam's yes only proves the assertion was
     * signed, not minted for us. Post every openid.* field back
     * with mode=check_authentication; trust only is_valid:true.
     * All failures raise the same fixed message. No details leak.
     *
     * @param array<string, mixed> $openidParams assertion fields from the callback query
     */
    public function verifyAssertion(array $openidParams): OAuthUserProfile
    {
        $fields = SteamOpenIdParameters::normalise($openidParams);

        // The assertion must come from Steam's own endpoint and the
        // fields we rely on must be inside the signed set, or an
        // unsigned return_to or claimed_id could be rewritten.
        $opEndpoint = $fields['openid.op_endpoint'] ?? '';
        if ($opEndpoint !== self::OPENID_ENDPOINT || !self::requiredFieldsAreSigned($fields['openid.signed'] ?? '')) {
            throw new OAuthExchangeException('OAuth exchange failed.');
        }

        $claimedId = $fields['openid.claimed_id'] ?? '';
        $steamId = SteamOpenIdParameters::steamIdFromClaimedId($claimedId);
        if ($steamId === null) {
            throw new OAuthExchangeException('OAuth exchange failed.');
        }

        $identity = $fields['openid.identity'] ?? null;
        if ($identity !== null && $identity !== $claimedId) {
            throw new OAuthExchangeException('OAuth exchange failed.');
        }

        $returnTo = $fields['openid.return_to'] ?? '';
        if (!$this->returnToMatches($returnTo)) {
            throw new OAuthExchangeException('OAuth exchange failed.');
        }

        $fields['openid.mode'] = 'check_authentication';

        try {
            $body = ($this->transport)(self::OPENID_ENDPOINT, $fields);
        } catch (Throwable) {
            throw new OAuthExchangeException('OAuth exchange failed.');
        }

        if ($body === null || !SteamOpenIdParameters::responseIsValid($body)) {
            throw new OAuthExchangeException('OAuth exchange failed.');
        }

        return new OAuthUserProfile($steamId, null, null);
    }

    /**
     * OpenID 2.0 lists the signed fields comma-separated, without
     * the openid. prefix. Everything the callback trusts must be in
     * that list.
     */
    private static function requiredFieldsAreSigned(string $signed): bool
    {
        $names = array_map(static fn (string $name): string => trim($name), explode(',', $signed));
        foreach (['op_endpoint', 'claimed_id', 'identity', 'return_to'] as $required) {
            if (!in_array($required, $names, true)) {
                return false;
            }
        }

        return true;
    }

    private static function isAbsoluteHttpUrl(string $value): bool
    {
        if ($value === '') {
            return false;
        }

        $parts = parse_url($value);
        if ($parts === false) {
            return false;
        }

        $scheme = $parts['scheme'] ?? null;
        $host = $parts['host'] ?? null;

        return ($scheme === 'http' || $scheme === 'https')
            && is_string($host)
            && $host !== '';
    }

    private function returnToWithState(string $state): string
    {
        if ($state === '' || self::urlHasQueryParameter($this->returnTo, 'state')) {
            return $this->returnTo;
        }

        $separator = match (true) {
            str_ends_with($this->returnTo, '?'), str_ends_with($this->returnTo, '&') => '',
            str_contains($this->returnTo, '?') => '&',
            default => '?',
        };

        return $this->returnTo . $separator . 'state=' . urlencode($state);
    }

    private function returnToMatches(string $returnTo): bool
    {
        if ($returnTo === $this->returnTo) {
            return true;
        }

        if (str_ends_with($this->returnTo, '?') || str_ends_with($this->returnTo, '&')) {
            return str_starts_with($returnTo, $this->returnTo);
        }

        $separator = str_contains($this->returnTo, '?') ? '&' : '?';

        return str_starts_with($returnTo, $this->returnTo . $separator);
    }

    private static function urlHasQueryParameter(string $url, string $name): bool
    {
        $queryStart = strpos($url, '?');
        if ($queryStart === false) {
            return false;
        }

        $query = substr($url, $queryStart + 1);
        $fragmentStart = strpos($query, '#');
        if ($fragmentStart !== false) {
            $query = substr($query, 0, $fragmentStart);
        }

        parse_str($query, $parameters);

        return array_key_exists($name, $parameters);
    }

}
