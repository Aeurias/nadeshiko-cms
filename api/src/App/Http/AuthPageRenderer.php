<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Session\CsrfService;
use Closure;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Views\Twig as TwigView;
use Throwable;

/**
 * Auth pages with pre-auth CSRF. Missing template gives a soft
 * 503. Trap: signed-in visitors still get a pre-auth token that
 * CsrfGate then rejects. Pass the live session token instead.
 */
final class AuthPageRenderer
{
    /**
     * @param null|Closure(string, array<string, mixed>): string $pageRenderer
     * @param null|Closure(): string $turnstileSiteKeyProvider Site key
     *        snapshot, settings-first in the composition root; null
     *        keeps the environment getenv fallback.
     */
    public function __construct(
        private readonly CsrfService $csrf,
        private readonly ?Closure $pageRenderer = null,
        private readonly ?Closure $turnstileSiteKeyProvider = null,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public function renderAuthPage(
        ServerRequestInterface $request,
        ResponseInterface $response,
        string $template,
        array $data,
    ): ResponseInterface {
        $existing = $this->csrf->reusablePreAuthToken(
            $request->getCookieParams()[CsrfService::COOKIE_NAME] ?? null,
        );
        $token = $existing ?? $this->csrf->issuePreAuthToken();
        if (($data['csrf_token'] ?? '') === '') {
            $data['csrf_token'] = $this->csrf->preAuthCookieValue($token);
        }
        if (!array_key_exists('turnstile_site_key', $data)) {
            if ($this->turnstileSiteKeyProvider !== null) {
                $data['turnstile_site_key'] = ($this->turnstileSiteKeyProvider)();
            } else {
                $siteKey = getenv('TURNSTILE_SITE_KEY');
                $data['turnstile_site_key'] = is_string($siteKey) ? $siteKey : '';
            }
        }

        return $this->renderPage($request, $response, $template, $data)
            ->withHeader(
                'Set-Cookie',
                HttpSupport::preAuthCookieHeader($this->csrf->preAuthCookieValue($token)),
            );
    }

    /**
     * Renders a public page that needs no pre-auth CSRF pair.
     *
     * @param array<string, mixed> $data
     */
    public function renderPublicPage(
        ServerRequestInterface $request,
        ResponseInterface $response,
        string $template,
        array $data,
    ): ResponseInterface {
        return $this->renderPage($request, $response, $template, $data);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function renderPage(
        ServerRequestInterface $request,
        ResponseInterface $response,
        string $template,
        array $data,
    ): ResponseInterface {
        // A fresh body: the response handed in may already carry a
        // gate failure, and the page must replace it rather than
        // render after it.
        $response = $response->withBody((new StreamFactory())->createStream());

        try {
            if ($this->pageRenderer !== null) {
                $response->getBody()->write(($this->pageRenderer)($template, $data));

                return $response->withHeader('Content-Type', 'text/html; charset=UTF-8');
            }

            $view = $request->getAttribute('view');
            if (!$view instanceof TwigView) {
                return HttpSupport::jsonResponse($response, 503, ['error' => 'template_unavailable']);
            }

            return $view->render($response, $template, $data);
        } catch (Throwable $error) {
            error_log('nadeshiko-cms: template ' . $template . ' failed: ' . $error::class);

            return HttpSupport::jsonResponse($response, 503, ['error' => 'template_unavailable']);
        }
    }
}
