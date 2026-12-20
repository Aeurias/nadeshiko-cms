<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\App\Http\Support\FormValues;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Resolves the client IP for handlers whose HttpSupport is optional.
 *
 * With the support object the trusted-proxy configuration applies;
 * without it the answer is REMOTE_ADDR only.
 */
final class ClientIpResolver
{
    public function __construct(
        private readonly ?HttpSupport $http = null,
    ) {
    }

    public function resolve(ServerRequestInterface $request): string
    {
        return $this->http !== null
            ? $this->http->clientIp($request)
            : FormValues::clientIp($request);
    }
}
