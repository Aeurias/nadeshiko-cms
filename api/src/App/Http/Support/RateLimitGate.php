<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http\Support;

use App\App\Http\HttpSupport;
use App\Auth\Srp6Verifier;
use App\RateLimit\RateLimitDecision;
use App\RateLimit\RateLimiterInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Rate-limit gate for the auth handlers: identifier
 * normalisation, bucket checks and failure recording.
 *
 * A null limiter, or an empty identifier, allows every check and
 * records nothing. The 429 answer goes through
 * HttpSupport::jsonResponse so the JSON shape never drifts.
 */
final class RateLimitGate
{
    public function __construct(
        private readonly ?RateLimiterInterface $rateLimiter = null,
    ) {
    }

    /**
     * Rate-limit IP identifier: an absent client IP falls into one
     * shared unknown bucket, never a silent allow.
     */
    public static function rateLimitIpIdentifier(string $clientIp): string
    {
        $trimmed = trim($clientIp);

        return $trimmed === '' ? 'unknown' : $trimmed;
    }

    /**
     * Rate-limit account identifier: email-shaped values are trimmed
     * and lowercased, usernames use the handlers' canonical form.
     */
    public static function rateLimitAccountIdentifier(string $rawIdentifier): string
    {
        $trimmed = trim($rawIdentifier);
        if ($trimmed === '') {
            return '';
        }

        if (str_contains($trimmed, '@')) {
            return mb_strtolower($trimmed);
        }

        return Srp6Verifier::asciiUpperOnlyLatin($trimmed);
    }

    public function checkRateLimit(string $scope, string $identifier): RateLimitDecision
    {
        if ($this->rateLimiter === null || $identifier === '') {
            return new RateLimitDecision(allowed: true, retryAfterSeconds: 0, attempts: 0);
        }

        return $this->rateLimiter->check($scope, $identifier);
    }

    public function recordRateLimitFailure(string $scope, string $identifier): void
    {
        if ($this->rateLimiter !== null && $identifier !== '') {
            $this->rateLimiter->recordFailure($scope, $identifier);
        }
    }

    public function recordRateLimitSuccess(string $scope, string $identifier): void
    {
        if ($this->rateLimiter !== null && $identifier !== '') {
            $this->rateLimiter->recordSuccess($scope, $identifier);
        }
    }

    public static function rateLimitedResponse(ResponseInterface $response, int $retryAfterSeconds): ResponseInterface
    {
        return HttpSupport::jsonResponse($response, 429, [
            'error' => 'rate_limited',
            'retry_after' => $retryAfterSeconds,
        ]);
    }
}
