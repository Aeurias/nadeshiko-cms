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
 * Wrapper over login, register and reset handlers. Gate order
 * lives in HttpSupport. Null dependencies are for tests only:
 * production must pass a rate limiter and a mailer.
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
