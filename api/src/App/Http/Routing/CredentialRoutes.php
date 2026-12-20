<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http\Routing;

use App\App\Http\EmailChangeHandler;
use App\App\Http\PasswordChangeHandler;
use Psr\Container\ContainerInterface;
use Slim\App as SlimApplication;

final class CredentialRoutes
{
    /**
     * @param SlimApplication<ContainerInterface|null> $app
     */
    public static function register(
        SlimApplication $app,
        ?PasswordChangeHandler $passwordChange,
        ?EmailChangeHandler $emailChange,
    ): void {
        if ($passwordChange !== null) {
            $app->get('/auth/password/change', $passwordChange->show(...));
            $app->post('/auth/password/change', $passwordChange->change(...));
        }

        if ($emailChange !== null) {
            $app->get('/profile/email', $emailChange->show(...));
            $app->post('/profile/email', $emailChange->change(...));
        }
    }
}
