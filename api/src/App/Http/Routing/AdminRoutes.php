<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http\Routing;

use App\App\Http\AdminOpsHandler;
use App\App\Http\AdminSettingsHandler;
use App\App\Http\AuditViewerHandler;
use Psr\Container\ContainerInterface;
use Slim\App as SlimApplication;

final class AdminRoutes
{
    /**
     * @param SlimApplication<ContainerInterface|null> $app
     */
    public static function register(
        SlimApplication $app,
        ?AuditViewerHandler $auditViewer,
        ?AdminSettingsHandler $adminSettings,
        ?AdminOpsHandler $adminOps,
    ): void {
        if ($auditViewer !== null) {
            $app->get('/admin/audit', $auditViewer->show(...));
        }

        if ($adminSettings !== null) {
            $app->get('/admin/settings', $adminSettings->show(...));
            $app->post('/admin/settings', $adminSettings->save(...));
            $app->post('/admin/settings/test-mail', $adminSettings->sendTestMail(...));
            // Branding files live on a writable volume outside the
            // docroot, so the application serves them. The kind is a
            // closed allowlist inside the handler.
            $app->get('/branding/{kind}', $adminSettings->brandingAsset(...));
        }

        if ($adminOps !== null) {
            $app->post('/admin/bans', $adminOps->ban(...));
            $app->post('/admin/bans/unban', $adminOps->unban(...));
            $app->post('/admin/users/force-reset', $adminOps->forcePasswordReset(...));
            $app->post('/admin/users/terminate-sessions', $adminOps->terminateSessions(...));
            $app->post('/admin/character-transfer', $adminOps->pdumpTransfer(...));
            $app->post('/admin/users/search', $adminOps->searchPlayers(...));
        }
    }
}
