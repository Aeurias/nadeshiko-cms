<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\RateLimit\RateLimitScope;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * IP throttle for the unauthenticated passkey sign-in endpoints.
 *
 * Both endpoints mint or burn server-side state, so a blocked caller
 * gets the house 429 before any challenge work.
 */
final class PasskeyAuthRateLimitGate
{
    public function __construct(
        private readonly HttpSupport $http,
    ) {
    }

    public function blocked(
        ServerRequestInterface $request,
        ResponseInterface $response,
    ): ?ResponseInterface {
        $identifier = $this->identifier($request);
        $decision = $this->http->checkRateLimit(RateLimitScope::PasskeyAuth->value, $identifier);
        if (!$decision->allowed) {
            return HttpSupport::rateLimitedResponse($response, $decision->retryAfterSeconds);
        }

        return null;
    }

    public function recordFailure(ServerRequestInterface $request): void
    {
        $this->http->recordRateLimitFailure(RateLimitScope::PasskeyAuth->value, $this->identifier($request));
    }

    public function recordSuccess(ServerRequestInterface $request): void
    {
        $this->http->recordRateLimitSuccess(RateLimitScope::PasskeyAuth->value, $this->identifier($request));
    }

    private function identifier(ServerRequestInterface $request): string
    {
        return HttpSupport::rateLimitIpIdentifier($this->http->clientIp($request));
    }
}
