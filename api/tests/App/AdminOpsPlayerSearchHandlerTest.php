<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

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
use App\Tests\App\Support\AdminOpsHandlerTestCase;
use App\Tests\App\Support\AdminOpsFakeAdminRepository;
use App\Tests\App\Support\AdminOpsFakeBanRepository;
use App\Tests\App\Support\AdminOpsFakeCharacterRepository;
use App\Tests\App\Support\AdminOpsFakeSoapExecutor;
use App\Tests\App\Support\AdminOpsFakeToolAuditRepository;

final class AdminOpsPlayerSearchHandlerTest extends AdminOpsHandlerTestCase
{
    public function testSearchPlayersRequiresAuthentication(): void
    {
        $response = $this->makeHandler()->searchPlayers(
            $this->postRequest([], ['q' => 'pla']),
            $this->response(),
        );

        self::assertSame(401, $response->getStatusCode());
        self::assertSame(['error' => 'authentication_required'], $this->jsonBody($response));
    }

    public function testSearchPlayersFindsSeededAccountByPartialName(): void
    {
        $adminSession = $this->sessionService->create(self::ADMIN_ID, 'password');

        $response = $this->makeHandler()->searchPlayers(
            $this->postRequest($this->sessionCookies($adminSession), ['q' => 'pla', '_csrf' => $adminSession->rawCsrfToken]),
            $this->response(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            ['players' => [['account_id' => self::TARGET_ID, 'username' => 'Player']]],
            $this->jsonBody($response),
        );
    }

    public function testSearchPlayersRejectsShortQuery(): void
    {
        $adminSession = $this->sessionService->create(self::ADMIN_ID, 'password');

        $response = $this->makeHandler()->searchPlayers(
            $this->postRequest($this->sessionCookies($adminSession), ['q' => 'p', '_csrf' => $adminSession->rawCsrfToken]),
            $this->response(),
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(['error' => 'invalid_search'], $this->jsonBody($response));
    }
}
