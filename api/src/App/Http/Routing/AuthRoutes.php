<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http\Routing;

use App\App\Http\AuthHandlers;
use Psr\Container\ContainerInterface;
use Slim\App as SlimApplication;

final class AuthRoutes
{
    /**
     * @param SlimApplication<ContainerInterface|null> $app
     */
    public static function register(SlimApplication $app, AuthHandlers $handlers): void
    {
        $app->get('/auth/login', $handlers->loginPage(...));
        $app->post('/auth/login', $handlers->login(...));
        $app->post('/auth/logout', $handlers->logout(...));
        $app->get('/auth/register', $handlers->registerPage(...));
        $app->post('/auth/register', $handlers->register(...));
        $app->get('/auth/password/forgot', $handlers->passwordForgotPage(...));
        $app->post('/auth/password/request-reset', $handlers->requestPasswordReset(...));
        $app->get('/auth/password/reset', $handlers->passwordResetPage(...));
        $app->post('/auth/password/reset', $handlers->resetPassword(...));
        $app->get('/auth/verify-email', $handlers->verifyEmailPage(...));
        $app->post('/auth/verify-email', $handlers->verifyEmail(...));
        $app->get('/connect', $handlers->connectPage(...));
    }
}
