<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\App\Wiring\AuthHandlerDependencies;
use App\App\Wiring\AuthHandlerGraph;
use App\Auth\AccountRepositoryInterface;
use App\Auth\PasswordPolicy;
use App\Auth\TokenService;
use App\Auth\TurnstileVerifierInterface;
use App\Session\SessionService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Facade for the auth route handlers.
 *
 * All work delegates to the per-flow handlers: LoginHandler,
 * RegisterHandler and PasswordResetHandler, on the shared
 * HttpSupport gates. AuthHandlerGraph builds that graph so this
 * class only exposes the route entry points.
 *
 * Handlers call services only. They never log or echo passwords,
 * salts, verifiers, session tokens or reset tokens, and every POST
 * answer is JSON in this task. Form redirects (303 on success for
 * browser posts) are a follow-up once the templates post for real.
 *
 * A null mailer resolves to NullMailer, a null link factory
 * resolves from APP_URL, and a null stored-email lookup means no
 * account mail is ever sent. A null rate limiter means no
 * limiting and is acceptable only for legacy test wiring:
 * production wiring in public/index.php must supply a limiter and
 * treats RATE_LIMIT_ENABLED=0 as a wiring error. The facade env
 * toggle itself applies only to direct (test) construction. A null
 * security-event repository means no events are recorded;
 * recording itself is best-effort in every handler.
 */
final class AuthHandlers
{
    private readonly AuthHandlerGraph $graph;

    public function __construct(
        AccountRepositoryInterface $accounts,
        SessionService $sessions,
        TurnstileVerifierInterface $turnstile,
        PasswordPolicy $passwordPolicy,
        TokenService $tokens,
        AuthHandlerDependencies $dependencies = new AuthHandlerDependencies(),
    ) {
        $this->graph = AuthHandlerGraph::build(
            $accounts,
            $sessions,
            $turnstile,
            $passwordPolicy,
            $tokens,
            $dependencies,
        );
    }

    public function loginPage(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->graph->login->loginPage($request, $response);
    }

    public function registerPage(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->graph->register->registerPage($request, $response);
    }

    public function passwordForgotPage(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->graph->passwordReset->passwordForgotPage($request, $response);
    }

    public function passwordResetPage(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->graph->passwordReset->passwordResetPage($request, $response);
    }

    public function login(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->graph->login->login($request, $response);
    }

    public function logout(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->graph->login->logout($request, $response);
    }

    public function register(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->graph->register->register($request, $response);
    }

    public function requestPasswordReset(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->graph->passwordReset->requestPasswordReset($request, $response);
    }

    public function resetPassword(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->graph->passwordReset->resetPassword($request, $response);
    }

    public function verifyEmailPage(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->graph->register->verifyEmailPage($request, $response);
    }

    public function verifyEmail(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->graph->register->verifyEmail($request, $response);
    }

    public function connectPage(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->graph->connectionGuide->connectPage($request, $response);
    }
}
