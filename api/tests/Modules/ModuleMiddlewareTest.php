<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Modules;

use App\Modules\ModuleMiddleware;
use App\Modules\ModuleRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class ModuleMiddlewareTest extends TestCase
{
    public function testModulesCanReplaceTheRequestAndModifyTheResponse(): void
    {
        $registry = new ModuleRegistry();
        $registry->on('request.received', static fn (mixed $request): mixed
            => $request instanceof ServerRequestInterface
                ? $request->withHeader('X-Module', 'seen')
                : $request);
        $registry->on('response.ready', static fn (mixed $response): mixed
            => $response instanceof ResponseInterface
                ? $response->withHeader('X-Module', 'done')
                : $response);

        $seenRequest = null;
        $handler = new MiddlewareTestHandler(function (ServerRequestInterface $request) use (&$seenRequest): ResponseInterface {
            $seenRequest = $request;

            return new Response(204);
        });

        $response = (new ModuleMiddleware($registry))->process(
            (new ServerRequestFactory())->createServerRequest('GET', '/'),
            $handler,
        );

        self::assertSame(204, $response->getStatusCode());
        self::assertSame('done', $response->getHeaderLine('X-Module'));
        self::assertSame('seen', $seenRequest?->getHeaderLine('X-Module'));
    }

    public function testAnInvalidFilterResultIsIgnored(): void
    {
        $registry = new ModuleRegistry();
        $registry->on('request.received', static fn (): string => 'not a request');
        $registry->on('response.ready', static fn (): string => 'not a response');

        $response = (new ModuleMiddleware($registry))->process(
            (new ServerRequestFactory())->createServerRequest('GET', '/'),
            new MiddlewareTestHandler(static fn (): ResponseInterface => new Response(200)),
        );

        self::assertSame(200, $response->getStatusCode());
    }
}

final class MiddlewareTestHandler implements RequestHandlerInterface
{
    /**
     * @param callable(ServerRequestInterface): ResponseInterface $respond
     */
    public function __construct(private $respond)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return ($this->respond)($request);
    }
}
