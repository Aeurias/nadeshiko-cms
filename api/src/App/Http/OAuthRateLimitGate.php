<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\RateLimit\RateLimiterInterface;
use App\RateLimit\RateLimitScope;
use Psr\Http\Message\ResponseInterface;

/**
 * IP throttle for the OAuth start and callback endpoints.
 *
 * Only failed callbacks count toward the bucket; a successful
 * callback clears it. Linking several providers in a row therefore
 * never triggers the throttle. An absent client IP falls into one
 * shared unknown bucket, and a blocked caller gets the house 429
 * with Retry-After before any state or provider work.
 */
final class OAuthRateLimitGate
{
    public function __construct(
        private readonly ?RateLimiterInterface $rateLimiter,
    ) {
    }

    public function blocked(string $clientIp, ResponseInterface $response): ?ResponseInterface
    {
        if ($this->rateLimiter === null) {
            return null;
        }

        $identifier = $this->identifier($clientIp);
        $decision = $this->rateLimiter->check(RateLimitScope::OauthIp->value, $identifier);
        if ($decision->allowed) {
            return null;
        }

        return HttpSupport::jsonResponse($response, 429, ['error' => 'rate_limited'])
            ->withHeader('Retry-After', (string) $decision->retryAfterSeconds);
    }

    public function recordFailure(string $clientIp): void
    {
        if ($this->rateLimiter === null) {
            return;
        }

        $this->rateLimiter->recordFailure(RateLimitScope::OauthIp->value, $this->identifier($clientIp));
    }

    public function recordSuccess(string $clientIp): void
    {
        if ($this->rateLimiter === null) {
            return;
        }

        $this->rateLimiter->recordSuccess(RateLimitScope::OauthIp->value, $this->identifier($clientIp));
    }

    private function identifier(string $clientIp): string
    {
        return $clientIp === '' ? 'unknown' : $clientIp;
    }
}
