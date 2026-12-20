<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http\Routing;

use App\App\Http\PasskeyHandler;
use Psr\Container\ContainerInterface;
use Slim\App as SlimApplication;

final class PasskeyRoutes
{
    /**
     * @param SlimApplication<ContainerInterface|null> $app
     */
    public static function register(SlimApplication $app, ?PasskeyHandler $passkey): void
    {
        if ($passkey === null) {
            return;
        }

        $app->post('/profile/passkeys/registration/options', $passkey->registrationOptions(...));
        $app->post('/profile/passkeys/registration/finish', $passkey->registrationFinish(...));
        $app->get('/profile/passkeys', $passkey->credentials(...));
        $app->post('/profile/passkeys/rename', $passkey->rename(...));
        $app->post('/profile/passkeys/revoke', $passkey->revoke(...));
        $app->post('/auth/passkey/authentication/options', $passkey->authenticationOptions(...));
        $app->post('/auth/passkey/authentication/finish', $passkey->authenticationFinish(...));
    }
}
