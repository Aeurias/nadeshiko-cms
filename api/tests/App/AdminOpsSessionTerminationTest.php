<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\App\Http\AdminOpsRequestGate;
use App\App\Http\AdminOpsSessionTermination;
use App\App\Http\HttpSupport;
use App\App\Http\ProfileSessionResolver;
use App\Session\CsrfService;
use App\Session\SessionService;
use App\Tests\App\Support\AdminOpsFakeAdminRepository;
use App\Tests\App\Support\FakeAccountRepository;
use App\Tests\App\Support\FakeTurnstile;
use App\Tests\Auth\InMemorySessionRepository;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

require_once __DIR__ . '/Support/HandlerFakes.php';

final class AdminOpsSessionTerminationTest extends TestCase
{
    private const int ADMIN_ID = 42;

    private const int TARGET_ID = 7;

    public function testTerminatesEverySessionAcrossPages(): void
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $clock = fn (): DateTimeImmutable => $now;
        $repository = new InMemorySessionRepository();
        $sessions = new SessionService($repository, $clock);
        $tokens = [];
        for ($index = 0; $index < 201; $index++) {
            $tokens[] = $sessions->create(self::TARGET_ID, 'password')->rawToken;
        }
        $admin = $sessions->create(self::ADMIN_ID, 'password');

        $csrf = new CsrfService(static fn (): string => 'test-app-key');
        $http = new HttpSupport($csrf, $sessions, new FakeTurnstile(true));
        $admins = new AdminOpsFakeAdminRepository();
        $admins->grant(self::ADMIN_ID, null, $now);
        $gate = new AdminOpsRequestGate(
            new ProfileSessionResolver($sessions, $http),
            $admins,
            $http,
        );
        $termination = new AdminOpsSessionTermination($gate, $repository, null, new FakeAccountRepository());

        $request = (new ServerRequestFactory())->createServerRequest('POST', '/admin/ops', [
            'REMOTE_ADDR' => '127.0.0.1',
        ])
            ->withCookieParams([
                SessionService::COOKIE_NAME => $admin->rawToken,
                CsrfService::SESSION_CSRF_COOKIE_NAME => $admin->rawCsrfToken,
            ])
            ->withParsedBody([
                '_csrf' => $admin->rawCsrfToken,
                'account_id' => (string) self::TARGET_ID,
            ]);

        $response = $termination->terminateSessions(
            $request,
            (new ResponseFactory())->createResponse(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            ['status' => 'ok', 'terminated' => 201],
            $this->jsonBody($response),
        );
        foreach ($tokens as $token) {
            self::assertNull($sessions->find($token));
        }
        self::assertSame([], $repository->listForAccount(self::TARGET_ID, 200));
    }

    /**
     * @return array<string, mixed>
     */
    private function jsonBody(ResponseInterface $response): array
    {
        $decoded = json_decode((string) $response->getBody(), true);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
