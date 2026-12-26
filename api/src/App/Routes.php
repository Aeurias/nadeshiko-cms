<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App;

use App\App\Http\AuthHandlers;
use App\App\Http\FailClosedAccountRepository;
use App\App\Http\FailClosedTurnstileVerifier;
use App\App\Http\InMemorySessionRepository;
use App\App\Http\Routing\AdminRoutes;
use App\App\Http\Routing\AnnouncementRoutes;
use App\App\Http\Routing\ArmoryRoutes;
use App\App\Http\Routing\AuthRoutes;
use App\App\Http\Routing\ClaimRoutes;
use App\App\Http\Routing\CredentialRoutes;
use App\App\Http\Routing\DataExportRoutes;
use App\App\Http\Routing\HealthRoutes;
use App\App\Http\Routing\LeaderboardRoutes;
use App\App\Http\Routing\OAuthRoutes;
use App\App\Http\Routing\PasskeyRoutes;
use App\App\Http\Routing\ProfileRoutes;
use App\App\Http\Routing\PublicPageRoutes;
use App\App\Http\Routing\SitemapRoutes;
use App\App\Http\Routing\PlayerMapRoutes;
use App\App\Http\Routing\StatusRoutes;
use App\App\Http\Routing\SteamRoutes;
use App\App\Http\Routing\ToolRoutes;
use App\App\Wiring\AuthHandlerDependencies;
use App\App\Wiring\RouteHandlers;
use App\Auth\PasswordPolicy;
use App\Auth\TokenService;
use App\Session\CsrfService;
use App\Session\SessionService;
use Psr\Container\ContainerInterface;
use Slim\App as SlimApplication;

final class Routes
{
    /**
     * Registers every route through the per-area routing classes.
     *
     * The delegation order is part of the contract: Slim matches in
     * registration order, and FastRoute rejects a static route that a
     * previously registered variable route would shadow. Register the
     * fixed Steam routes before the variable /auth/oauth/{provider}
     * routes, so /auth/oauth/steam/callback reaches the Steam handler.
     *
     * @param SlimApplication<ContainerInterface|null> $app
     */
    public static function register(
        SlimApplication $app,
        ?AuthHandlers $handlers = null,
        ?RouteHandlers $routeHandlers = null,
    ): void {
        $routeHandlers ??= new RouteHandlers();

        HealthRoutes::register($app, $routeHandlers->health);
        StatusRoutes::register($app, $routeHandlers->status, $routeHandlers->statusPage);
        PlayerMapRoutes::register($app, $routeHandlers->playerMap);

        $handlers ??= self::defaultHandlers();
        AuthRoutes::register($app, $handlers);
        SteamRoutes::register($app, $routeHandlers->steamAuth);
        OAuthRoutes::register($app, $routeHandlers->oauthHandler);
        CredentialRoutes::register($app, $routeHandlers->passwordChange, $routeHandlers->emailChange);
        ArmoryRoutes::register($app, $routeHandlers->characterDetail, $routeHandlers->guildViewer, $routeHandlers->armorySearch, $routeHandlers->armoryCharacter);
        ToolRoutes::register($app, $routeHandlers->playerTools);
        PublicPageRoutes::register(
            $app,
            $routeHandlers->privacy,
            $routeHandlers->licence,
            $routeHandlers->home,
            $routeHandlers->downloads,
            $routeHandlers->features,
            $routeHandlers->commands,
        );
        PasskeyRoutes::register($app, $routeHandlers->passkey);
        AnnouncementRoutes::register($app, $routeHandlers->announcements);
        AdminRoutes::register($app, $routeHandlers->auditViewer, $routeHandlers->adminSettings, $routeHandlers->adminOps);
        LeaderboardRoutes::register($app, $routeHandlers->leaderboards);
        DataExportRoutes::register($app, $routeHandlers->dataExport);
        SitemapRoutes::register($app, $routeHandlers->sitemap);
        ProfileRoutes::register(
            $app,
            $routeHandlers->profileSessions,
            $routeHandlers->profileCharacters,
            $routeHandlers->securityActivity,
            $routeHandlers->profileStepUp,
            $routeHandlers->signInMethods,
        );
        ClaimRoutes::register($app, $routeHandlers->claimHandler);
    }

    /**
     * Fail-closed handlers for callers that inject nothing yet, such
     * as public/index.php before the container wiring lands. Login
     * reads find no account, Turnstile always fails, and page
     * renders answer 503 when no Twig view is on the request. Real
     * PDO-backed services replace these once the wiring task lands.
     */
    private static function defaultHandlers(): AuthHandlers
    {
        $appKey = getenv('APP_KEY');

        return new AuthHandlers(
            new FailClosedAccountRepository(),
            new SessionService(new InMemorySessionRepository()),
            new FailClosedTurnstileVerifier(),
            new PasswordPolicy(),
            new TokenService(),
            new AuthHandlerDependencies(
                // requireConfiguredKey stays false here on purpose:
                // these fail-closed fallback handlers cannot authenticate
                // anyway (accounts and Turnstile fail closed), and
                // Routes::register() is called with zero arguments from
                // the index.php fallback catch, so throwing here would
                // fatal the whole app instead of serving fail-closed
                // pages. Production wiring in public/index.php passes
                // true so an empty APP_KEY fails closed there.
                csrfService: new CsrfService(
                    static fn (): string => $appKey === false ? '' : $appKey,
                    requireConfiguredKey: false,
                ),
            ),
        );
    }
}
