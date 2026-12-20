<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App\Support;

use App\App\Http\AdminOpsHandler;
use App\App\Http\HttpSupport;
use App\App\Http\ProfileSessionResolver;
use App\Auth\AdminAccountRepositoryInterface;
use App\Auth\TokenPurpose;
use App\Auth\TokenService;
use App\Auth\WebsiteBanRecord;
use App\Auth\WebsiteBanRepositoryInterface;
use App\Characters\CharacterRecord;
use App\Characters\CharacterRepositoryInterface;
use App\Mail\EmailTokenLinkFactory;
use App\RateLimit\InMemoryRateLimiter;
use App\RateLimit\RateLimiterInterface;
use App\Session\CreatedSession;
use App\Session\CsrfService;
use App\Session\SessionService;
use App\Tests\Auth\InMemorySessionRepository;
use App\Tool\CharacterDumpTool;
use App\Tool\SoapCommandExecutorInterface;
use App\Tool\SoapGateway;
use App\Tool\ToolAuditRecord;
use App\Tool\ToolAuditRepositoryInterface;
use App\Tool\ToolCommandException;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

final class AdminOpsFakeAdminRepository implements AdminAccountRepositoryInterface
{
    /**
     * @var array<int, true>
     */
    private array $adminIds = [];

    public function isAdmin(int $accountId): bool
    {
        return isset($this->adminIds[$accountId]);
    }

    public function grant(int $accountId, ?string $grantedBy, DateTimeImmutable $now): void
    {
        $this->adminIds[$accountId] = true;
    }

    public function revoke(int $accountId): void
    {
        unset($this->adminIds[$accountId]);
    }

    /**
     * @return list<int>
     */
    public function listAdminIds(): array
    {
        $ids = array_keys($this->adminIds);
        sort($ids);

        return $ids;
    }
}
