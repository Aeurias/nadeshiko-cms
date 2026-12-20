<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Auth\TokenService;
use App\Auth\WebsiteBanRepositoryInterface;
use App\Session\SessionService;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Website ban and unban actions.
 *
 * A ban revokes the account's sessions here. ProfileSessionResolver
 * and the sign-in gates also refuse a banned account, so a session
 * that survives a ban cannot reach account actions.
 */
final class AdminOpsBanActions
{
    public function __construct(
        private readonly AdminOpsRequestGate $gate,
        private readonly WebsiteBanRepositoryInterface $bans,
        private readonly SessionService $sessions,
        private readonly TokenService $tokens,
    ) {
    }

    public function ban(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $gate = $this->gate->gate($request, $response);
        if ($gate instanceof ResponseInterface) {
            return $gate;
        }
        $admin = $gate['admin'];
        $values = $gate['values'];

        $accountId = AdminOpsFormValues::accountId($values);
        if ($accountId === null || $accountId === $admin->accountId) {
            return HttpSupport::jsonResponse($response, 400, ['error' => 'invalid_account']);
        }

        try {
            $expiresAt = AdminOpsFormValues::expiry($values);
        } catch (InvalidArgumentException) {
            return HttpSupport::jsonResponse($response, 400, ['error' => 'invalid_expiry']);
        }

        $this->bans->ban(
            $accountId,
            AdminOpsFormValues::reason($values),
            $admin->accountId,
            $this->tokens->now(),
            $expiresAt,
        );
        $this->sessions->destroyAllForAccount($accountId);

        return HttpSupport::jsonResponse($response, 200, ['status' => 'ok']);
    }

    public function unban(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $gate = $this->gate->gate($request, $response);
        if ($gate instanceof ResponseInterface) {
            return $gate;
        }

        $accountId = AdminOpsFormValues::accountId($gate['values']);
        if ($accountId === null) {
            return HttpSupport::jsonResponse($response, 400, ['error' => 'invalid_account']);
        }

        $this->bans->unban($accountId);

        return HttpSupport::jsonResponse($response, 200, ['status' => 'ok']);
    }
}
