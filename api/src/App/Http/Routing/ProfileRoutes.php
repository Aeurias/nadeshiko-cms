<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http\Routing;

use App\App\Http\ProfileCharactersHandler;
use App\App\Http\ProfileSessionsHandler;
use App\App\Http\ProfileSignInMethodsHandler;
use App\App\Http\ProfileStepUpHandler;
use App\App\Http\SecurityActivityHandler;
use Psr\Container\ContainerInterface;
use Slim\App as SlimApplication;

final class ProfileRoutes
{
    /**
     * @param SlimApplication<ContainerInterface|null> $app
     */
    public static function register(
        SlimApplication $app,
        ?ProfileSessionsHandler $profileSessions,
        ?ProfileCharactersHandler $profileCharacters,
        ?SecurityActivityHandler $securityActivity,
        ?ProfileStepUpHandler $stepUp = null,
        ?ProfileSignInMethodsHandler $signInMethods = null,
    ): void {
        if ($profileSessions !== null) {
            $app->get('/profile', $profileSessions->index(...));
            $app->get('/profile/sessions', $profileSessions->show(...));
            $app->post('/profile/sessions/revoke', $profileSessions->revoke(...));
            $app->post('/profile/sessions/revoke-others', $profileSessions->revokeOthers(...));
        }

        if ($stepUp !== null) {
            $app->get('/profile/step-up', $stepUp->show(...));
            $app->post('/profile/step-up', $stepUp->submit(...));
        }

        if ($profileCharacters !== null) {
            $app->get('/profile/characters', $profileCharacters->show(...));
        }

        if ($securityActivity !== null) {
            $app->get('/profile/security-activity', $securityActivity->show(...));
        }

        if ($signInMethods !== null) {
            $app->get('/profile/sign-in-methods', $signInMethods->show(...));
        }
    }
}
