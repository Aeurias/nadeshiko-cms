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

final class AdminOpsCharacterDumpHandlerTest extends AdminOpsHandlerTestCase
{
    public function testPdumpTransferRequiresConfirmation(): void
    {
        $response = $this->makeHandler()->pdumpTransfer(
            $this->postAs($this->adminSession(), [
                'character' => 'Testname',
                'filename' => 'testname.sql',
            ]),
            $this->response(),
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(['error' => 'confirmation_required'], $this->jsonBody($response));
    }

    public function testPdumpTransferRejectsBadFilename(): void
    {
        $response = $this->makeHandler()->pdumpTransfer(
            $this->postAs($this->adminSession(), [
                'character' => 'Testname',
                'filename' => '../evil.sql',
                'confirm' => '1',
            ]),
            $this->response(),
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(['error' => 'invalid_filename'], $this->jsonBody($response));
    }

    public function testPdumpTransferUnavailableWithoutToolDependencies(): void
    {
        $response = $this->makeHandler()->pdumpTransfer(
            $this->postAs($this->adminSession(), [
                'character' => 'Testname',
                'filename' => 'testname.sql',
                'confirm' => '1',
            ]),
            $this->response(),
        );

        self::assertSame(503, $response->getStatusCode());
        self::assertSame(['error' => 'tool_unavailable'], $this->jsonBody($response));
    }

    public function testPdumpTransferRefusesOnlineCharacter(): void
    {
        $characters = new AdminOpsFakeCharacterRepository();
        $characters->add($this->character(online: true));
        $executor = new AdminOpsFakeSoapExecutor();

        $response = $this->makeHandler(
            characters: $characters,
            characterDump: $this->dumpTool($characters, $executor),
        )->pdumpTransfer(
            $this->postAs($this->adminSession(), [
                'character' => 'Testname',
                'filename' => 'testname.sql',
                'confirm' => '1',
            ]),
            $this->response(),
        );

        self::assertSame(409, $response->getStatusCode());
        self::assertSame(['error' => 'character_online'], $this->jsonBody($response));
        self::assertSame([], $executor->commands);
    }

    public function testPdumpTransferUnknownCharacterIs404(): void
    {
        $characters = new AdminOpsFakeCharacterRepository();
        $executor = new AdminOpsFakeSoapExecutor();

        $response = $this->makeHandler(
            characters: $characters,
            characterDump: $this->dumpTool($characters, $executor),
        )->pdumpTransfer(
            $this->postAs($this->adminSession(), [
                'character' => 'Missingname',
                'filename' => 'missingname.sql',
                'confirm' => '1',
            ]),
            $this->response(),
        );

        self::assertSame(404, $response->getStatusCode());
        self::assertSame(['error' => 'character_not_found'], $this->jsonBody($response));
        self::assertSame([], $executor->commands);
    }
}
