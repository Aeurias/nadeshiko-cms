<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Auth\AdminAccountRepositoryInterface;
use App\Session\SessionRecord;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Shared gate for admin operations.
 *
 * Reads first (401 unauthenticated, 403 non-admin), then runs
 * the session CSRF check. Returns the admin session and the form
 * values, or the failure response to send as-is.
 */
final class AdminOpsRequestGate
{
    public function __construct(
        private readonly ProfileSessionResolver $resolver,
        private readonly AdminAccountRepositoryInterface $admins,
        private readonly HttpSupport $http,
    ) {
    }

    /**
     * @return array{admin: SessionRecord, values: array<string, mixed>}|ResponseInterface
     */
    public function gate(
        ServerRequestInterface $request,
        ResponseInterface $response,
    ): array|ResponseInterface {
        $admin = $this->requireAdmin($request, $response);
        if ($admin instanceof ResponseInterface) {
            return $admin;
        }

        $values = $this->http->formValues($request);
        $failure = $this->http->requireCsrf($request, $response, $values);
        if ($failure !== null) {
            return $failure;
        }

        return ['admin' => $admin, 'values' => $values];
    }

    private function requireAdmin(
        ServerRequestInterface $request,
        ResponseInterface $response,
    ): SessionRecord|ResponseInterface {
        $session = $this->resolver->resolve($request);
        if ($session === null) {
            return HttpSupport::jsonResponse($response, 401, ['error' => 'authentication_required']);
        }

        if (!$this->admins->isAdmin($session->accountId)) {
            return HttpSupport::jsonResponse($response, 403, ['error' => 'admin_required']);
        }

        return $session;
    }
}
