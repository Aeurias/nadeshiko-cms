<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Auth\OAuth\OAuthStateService;
use App\Auth\OAuth\SteamOpenIdParameters;
use App\RateLimit\RateLimitScope;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The guards in front of the Steam OpenID callback and start.
 *
 * A callback is accepted only when the outer state matches the
 * browser cookie, the state signature and expiry verify, and the
 * state inside the signed openid.return_to is the same value. That
 * last check stops a captured assertion from being redeemed in
 * another browser that holds its own state cookie.
 *
 * Both endpoints share one per-IP throttle, so unauthenticated
 * callers cannot flood state minting or outbound Steam verification.
 * Only failed callbacks count toward the bucket; a successful
 * callback clears it, so linking and signing in normally never
 * triggers the throttle.
 */
final readonly class SteamCallbackGuard
{
    public function __construct(
        private OAuthStateService $states,
        private ?HttpSupport $http,
    ) {
    }

    /**
     * @param array<string, mixed> $query
     */
    public function callbackStateIsValid(
        array $query,
        string $queryState,
        string $cookieState,
    ): bool {
        if ($queryState === '' || $cookieState === ''
            || !hash_equals($cookieState, $queryState)
            || !$this->states->verify($queryState)) {
            return false;
        }

        // The query string may carry underscore-mangled names, so
        // normalise exactly like the provider does.
        $returnTo = SteamOpenIdParameters::normalise($query)['openid.return_to'] ?? '';
        if ($returnTo === '') {
            return false;
        }

        $returnQuery = [];
        parse_str((string) parse_url($returnTo, PHP_URL_QUERY), $returnQuery);
        $returnState = $returnQuery['state'] ?? '';

        return is_string($returnState) && $returnState !== '' && hash_equals($cookieState, $returnState);
    }

    public function rateLimited(
        ServerRequestInterface $request,
        ResponseInterface $response,
    ): ?ResponseInterface {
        if ($this->http === null) {
            return null;
        }

        $decision = $this->http->checkRateLimit(RateLimitScope::OauthIp->value, $this->identifier($request));
        if (!$decision->allowed) {
            return HttpSupport::rateLimitedResponse($response, $decision->retryAfterSeconds);
        }

        return null;
    }

    public function recordFailure(ServerRequestInterface $request): void
    {
        if ($this->http === null) {
            return;
        }

        $this->http->recordRateLimitFailure(RateLimitScope::OauthIp->value, $this->identifier($request));
    }

    public function recordSuccess(ServerRequestInterface $request): void
    {
        if ($this->http === null) {
            return;
        }

        $this->http->recordRateLimitSuccess(RateLimitScope::OauthIp->value, $this->identifier($request));
    }

    private function identifier(ServerRequestInterface $request): string
    {
        $identifier = $this->http === null ? '' : $this->http->clientIp($request);

        return $identifier === '' ? 'unknown' : $identifier;
    }
}
