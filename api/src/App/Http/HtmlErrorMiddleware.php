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
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Twig\Environment;

/**
 * Turns JSON error answers into browser pages for HTML requests.
 *
 * Handlers answer errors as JSON, which is right for API clients but
 * reads as a bare blob in a browser. For requests that accept HTML:
 * an unauthenticated page view is redirected to the sign-in page with
 * a return path, and a stale CSRF token renders a short page telling
 * the visitor to reload and try again. Anything else, and every
 * non-HTML request, passes through untouched.
 */
final class HtmlErrorMiddleware implements MiddlewareInterface
{
    private const string SIGN_IN_PATH = '/auth/login';

    public function __construct(
        private readonly Environment $twig,
        private readonly ResponseFactoryInterface $responses,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);
        if (!$this->wantsHtml($request)) {
            return $response;
        }

        $error = self::errorCode($response);
        $path = $request->getUri()->getPath();

        if ($response->getStatusCode() === 401 && $error === 'authentication_required'
            && $request->getMethod() === 'GET' && !str_starts_with($path, '/auth/')) {
            $query = $request->getUri()->getQuery();
            $return = $query === '' ? $path : $path . '?' . $query;

            return $this->responses->createResponse(303)
                ->withHeader('Location', self::SIGN_IN_PATH . '?return=' . rawurlencode($return));
        }

        if ($error === 'csrf_failed') {
            return $this->page(
                400,
                'error/400.twig',
                'This page has gone stale. Reload the page, then try again.',
            );
        }

        return $response;
    }

    private function wantsHtml(ServerRequestInterface $request): bool
    {
        return str_contains(strtolower($request->getHeaderLine('Accept')), 'text/html');
    }

    private static function errorCode(ResponseInterface $response): ?string
    {
        $body = (string) $response->getBody();
        $response->getBody()->rewind();
        $decoded = json_decode($body, true);
        $error = is_array($decoded) ? ($decoded['error'] ?? null) : null;

        return is_string($error) ? $error : null;
    }

    private function page(int $statusCode, string $template, string $message): ResponseInterface
    {
        $response = $this->responses->createResponse($statusCode)
            ->withHeader('Content-Type', 'text/html; charset=utf-8');
        $response->getBody()->write($this->twig->render($template, [
            'status_code' => $statusCode,
            'error_message' => $message,
        ]));

        return $response;
    }
}
