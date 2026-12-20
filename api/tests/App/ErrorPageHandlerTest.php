<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\App\Http\ErrorPageHandler;
use PHPUnit\Framework\TestCase;
use Slim\Exception\HttpMethodNotAllowedException;
use Slim\Exception\HttpNotFoundException;
use Slim\Factory\AppFactory;
use Slim\Handlers\ErrorHandler;
use Slim\Psr7\Factory\ServerRequestFactory;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class ErrorPageHandlerTest extends TestCase
{
    public function testNotFoundRendersTheHousePageEvenWithDetailsDisplayed(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/missing');
        $response = ($this->handler())($request, new HttpNotFoundException($request), true, false, false);

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('text/html; charset=utf-8', $response->getHeaderLine('Content-Type'));
        self::assertSame('error-page:404', (string) $response->getBody());
    }

    public function testMethodNotAllowedRendersThe404TemplateWith405(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/privacy');
        $response = ($this->handler())($request, new HttpMethodNotAllowedException($request), true, false, false);

        self::assertSame(405, $response->getStatusCode());
        self::assertSame('error-page:405', (string) $response->getBody());
    }

    public function testMethodNotAllowedKeepsTheAllowHeader(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/privacy');
        $exception = (new HttpMethodNotAllowedException($request))->setAllowedMethods(['GET', 'HEAD']);
        $response = ($this->handler())($request, $exception, true, false, false);

        self::assertSame(405, $response->getStatusCode());
        self::assertSame('GET, HEAD', $response->getHeaderLine('Allow'));
        self::assertSame('error-page:405', (string) $response->getBody());
    }

    public function testServerErrorHidesDetailsWhenTheyAreNotDisplayed(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/');
        $response = ($this->handler())($request, new \RuntimeException('secret detail'), false, false, false);

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('error-page:500', (string) $response->getBody());
        self::assertStringNotContainsString('secret detail', (string) $response->getBody());
    }

    public function testServerErrorKeepsTheDefaultHandlerInDevelopment(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/');
        $response = ($this->handler())($request, new \RuntimeException('visible detail'), true, false, false);

        self::assertSame(500, $response->getStatusCode());
        self::assertStringContainsString('visible detail', (string) $response->getBody());
    }

    private function handler(): ErrorPageHandler
    {
        $app = AppFactory::create();
        $app->addRoutingMiddleware();
        $errorMiddleware = $app->addErrorMiddleware(true, false, false);
        $defaultHandler = $errorMiddleware->getDefaultErrorHandler();
        self::assertInstanceOf(ErrorHandler::class, $defaultHandler);

        $twig = new Environment(new ArrayLoader([
            'error/404.twig' => 'error-page:{{ status_code }}',
            'error/500.twig' => 'error-page:{{ status_code }}',
        ]));

        return new ErrorPageHandler($defaultHandler, $twig, $app->getResponseFactory());
    }
}
