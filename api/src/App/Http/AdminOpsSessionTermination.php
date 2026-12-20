<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Auth\AccountRepositoryInterface;
use App\RateLimit\RateLimitScope;
use App\RateLimit\RateLimiterInterface;
use App\Session\SessionRepositoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Terminates every session for an account and clears its
 * rate-limit buckets.
 */
final class AdminOpsSessionTermination
{
    public function __construct(
        private readonly AdminOpsRequestGate $gate,
        private readonly SessionRepositoryInterface $sessionRepository,
        private readonly ?RateLimiterInterface $rateLimiter,
        private readonly AccountRepositoryInterface $accounts,
    ) {
    }

    public function terminateSessions(
        ServerRequestInterface $request,
        ResponseInterface $response,
    ): ResponseInterface {
        $gate = $this->gate->gate($request, $response);
        if ($gate instanceof ResponseInterface) {
            return $gate;
        }

        $accountId = AdminOpsFormValues::accountId($gate['values']);
        if ($accountId === null) {
            return HttpSupport::jsonResponse($response, 400, ['error' => 'invalid_account']);
        }

        $terminated = 0;
        do {
            $records = $this->sessionRepository->listForAccount($accountId, 200);
            foreach ($records as $record) {
                $this->sessionRepository->deleteByTokenHash($record->tokenHash);
                $terminated++;
            }
        } while ($records !== []);

        $this->clearAccountRateLimitBuckets($accountId);

        return HttpSupport::jsonResponse($response, 200, [
            'status' => 'ok',
            'terminated' => $terminated,
        ]);
    }

    /**
     * Login buckets are keyed by the canonical account identifier
     * (RateLimitGate::rateLimitAccountIdentifier over the stored
     * username), so clearing uses that same identifier, hashed
     * inside the limiter.
     */
    private function clearAccountRateLimitBuckets(int $accountId): void
    {
        if ($this->rateLimiter === null) {
            return;
        }

        $account = $this->accounts->findById($accountId);
        if ($account === null) {
            return;
        }

        $identifier = HttpSupport::rateLimitAccountIdentifier($account->username);
        if ($identifier === '') {
            return;
        }

        $this->rateLimiter->clearBucket(RateLimitScope::LoginAccount->value, $identifier);
        $this->rateLimiter->clearBucket(RateLimitScope::ResetAccount->value, $identifier);
    }
}
