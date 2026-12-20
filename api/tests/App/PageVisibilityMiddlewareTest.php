<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\App\Middleware\PageVisibilityMiddleware;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Exception\HttpNotFoundException;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

final class PageVisibilityMiddlewareTest extends TestCase
{
    public function testDisabledPrefixCoversExactPathAndChildren(): void
    {
        $middleware = new PageVisibilityMiddleware(['/armory' => false]);

        foreach (['/armory', '/armory/search', '/armory/character/7'] as $path) {
            try {
                $this->dispatch($middleware, $path);
                self::fail('Expected HttpNotFoundException for ' . $path);
            } catch (HttpNotFoundException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testSimilarPathIsNotCovered(): void
    {
        $response = $this->dispatch(new PageVisibilityMiddleware(['/boards' => false]), '/boardssomething');

        self::assertSame(200, $response->getStatusCode());
    }

    public function testEnabledPrefixPassesThrough(): void
    {
        $response = $this->dispatch(new PageVisibilityMiddleware(['/boards' => true]), '/boards');

        self::assertSame(200, $response->getStatusCode());
    }

    private function dispatch(PageVisibilityMiddleware $middleware, string $path): ResponseInterface
    {
        return $middleware->process(
            (new ServerRequestFactory())->createServerRequest('GET', $path),
            new class () implements RequestHandlerInterface {
                public function handle(ServerRequestInterface $request): ResponseInterface
                {
                    return (new ResponseFactory())->createResponse(200);
                }
            },
        );
    }
}
