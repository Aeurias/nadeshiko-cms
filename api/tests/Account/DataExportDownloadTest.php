<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Account;

use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

final class DataExportDownloadTest extends DataExportTestCase
{
    public function testExportDownloadRequiresStepUp(): void
    {
        $this->seedAllStores();
        $handler = $this->makeHandler();
        $created = $this->sessionService->create(42, 'password', false, '127.0.0.1', 'DataExportTest/1.0');

        $noStepUp = $handler->show($this->exportRequest($created->rawToken), (new ResponseFactory())->createResponse());
        self::assertSame(403, $noStepUp->getStatusCode());

        $this->sessionService->markStepUp($created->rawToken);
        $response = $handler->show($this->exportRequest($created->rawToken), (new ResponseFactory())->createResponse());

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('attachment', $response->getHeaderLine('Content-Disposition'));
        self::assertStringContainsString('PlayerOne', (string) $response->getBody());
    }

    public function testExportDownloadWithoutSessionAnswers401(): void
    {
        $handler = $this->makeHandler();

        $response = $handler->show(
            (new ServerRequestFactory())->createServerRequest('GET', '/profile/data-export'),
            (new ResponseFactory())->createResponse(),
        );

        self::assertSame(401, $response->getStatusCode());
    }
}
