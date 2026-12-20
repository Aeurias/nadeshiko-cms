<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Wiring;

use App\Tool\SoapClientExecutor;
use App\Tool\SoapGateway;
use App\Tool\ToolAuditRepositoryInterface;
use Closure;
use DateTimeImmutable;

final class SoapGatewayWiring
{
    /**
     * @param Closure(): DateTimeImmutable $clock
     */
    public static function create(
        string $endpoint,
        string $username,
        string $password,
        ToolAuditRepositoryInterface $audit,
        Closure $clock,
    ): SoapGateway {
        return new SoapGateway(
            SoapClientExecutor::fromEndpoint(
                trim($endpoint),
                trim($username) !== '' ? $username : null,
                trim($password) !== '' ? $password : null,
            ),
            $audit,
            $clock,
        );
    }
}
