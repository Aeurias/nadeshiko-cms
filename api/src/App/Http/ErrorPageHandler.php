<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpMethodNotAllowedException;
use Slim\Exception\HttpNotFoundException;
use Slim\Handlers\ErrorHandler;
use Throwable;
use Twig\Environment;

/**
 * House error pages for the HTTP error middleware.
 *
 * The Slim default handler still runs first, so its logging and the
 * detailed development page are preserved. In their place this handler
 * renders the house 404 (and 405) page always, and a generic 500 page
 * whenever error details are not displayed. The full development error
 * page is kept when details are shown.
 */
final class ErrorPageHandler
{
    public function __construct(
        private readonly ErrorHandler $defaultHandler,
        private readonly Environment $twig,
        private readonly ResponseFactoryInterface $responses,
    ) {
    }

    public function __invoke(
        ServerRequestInterface $request,
        Throwable $exception,
        bool $displayErrorDetails,
        bool $logErrors,
        bool $logErrorDetails,
    ): ResponseInterface {
        $default = ($this->defaultHandler)($request, $exception, $displayErrorDetails, $logErrors, $logErrorDetails);

        if ($exception instanceof HttpNotFoundException) {
            return $this->render(404, 'error/404.twig');
        }

        if ($exception instanceof HttpMethodNotAllowedException) {
            $page = $this->render(405, 'error/404.twig');
            $allow = $default->getHeaderLine('Allow');

            return $allow === '' ? $page : $page->withHeader('Allow', $allow);
        }

        if (!$displayErrorDetails) {
            return $this->render(500, 'error/500.twig');
        }

        return $default;
    }

    private function render(int $statusCode, string $template): ResponseInterface
    {
        $response = $this->responses->createResponse($statusCode)
            ->withHeader('Content-Type', 'text/html; charset=utf-8');
        $response->getBody()->write($this->twig->render($template, ['status_code' => $statusCode]));

        return $response;
    }
}
