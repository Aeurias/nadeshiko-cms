<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Wiring;

use App\App\Http\AccessibilityPageHandler;
use App\App\Http\AdminOpsHandler;
use App\App\Http\AdminSettingsHandler;
use App\App\Http\AnnouncementsHandler;
use App\App\Http\ArmoryCharacterHandler;
use App\App\Http\ArmorySearchHandler;
use App\App\Http\AuditViewerHandler;
use App\App\Http\CharacterDetailHandler;
use App\App\Http\ClaimHandler;
use App\App\Http\DownloadsHandler;
use App\App\Http\EmailChangeHandler;
use App\App\Http\GuildViewerHandler;
use App\App\Http\HealthHandler;
use App\App\Http\HomeHandler;
use App\App\Http\LeaderboardsHandler;
use App\App\Http\LicencePageHandler;
use App\App\Http\OAuthHandler;
use App\App\Http\PasskeyHandler;
use App\App\Http\PasswordChangeHandler;
use App\App\Http\PlayerToolsHandler;
use App\App\Http\PrivacyNoticeHandler;
use App\App\Http\ProfileCharactersHandler;
use App\App\Http\ProfileDataExportHandler;
use App\App\Http\ProfileSessionsHandler;
use App\App\Http\ProfileSignInMethodsHandler;
use App\App\Http\ProfileStepUpHandler;
use App\App\Http\SecurityActivityHandler;
use App\App\Http\ServerCommandsHandler;
use App\App\Http\ServerFeaturesHandler;
use App\App\Http\SitemapHandler;
use App\App\Http\StatusHandler;
use App\App\Http\StatusPageHandler;
use App\App\Http\PlayerMapHandler;
use App\App\Http\SteamAuthHandler;

/**
 * Optional route handlers for Routes::register().
 *
 * The composition root fills the ones it could wire. A null field
 * keeps the route out, or falls back to a fail-closed handler where
 * Routes has one.
 */
final readonly class RouteHandlers
{
    public function __construct(
        public ?StatusHandler $status = null,
        public ?StatusPageHandler $statusPage = null,
        public ?PlayerMapHandler $playerMap = null,
        public ?ProfileSessionsHandler $profileSessions = null,
        public ?ProfileSignInMethodsHandler $signInMethods = null,
        public ?ProfileStepUpHandler $profileStepUp = null,
        public ?ProfileCharactersHandler $profileCharacters = null,
        public ?SecurityActivityHandler $securityActivity = null,
        public ?ClaimHandler $claimHandler = null,
        public ?OAuthHandler $oauthHandler = null,
        public ?PasswordChangeHandler $passwordChange = null,
        public ?EmailChangeHandler $emailChange = null,
        public ?CharacterDetailHandler $characterDetail = null,
        public ?GuildViewerHandler $guildViewer = null,
        public ?ArmorySearchHandler $armorySearch = null,
        public ?ArmoryCharacterHandler $armoryCharacter = null,
        public ?PlayerToolsHandler $playerTools = null,
        public ?HealthHandler $health = null,
        public ?PrivacyNoticeHandler $privacy = null,
        public ?LicencePageHandler $licence = null,
        public ?PasskeyHandler $passkey = null,
        public ?AnnouncementsHandler $announcements = null,
        public ?AuditViewerHandler $auditViewer = null,
        public ?AdminSettingsHandler $adminSettings = null,
        public ?AdminOpsHandler $adminOps = null,
        public ?LeaderboardsHandler $leaderboards = null,
        public ?SteamAuthHandler $steamAuth = null,
        public ?ProfileDataExportHandler $dataExport = null,
        public ?SitemapHandler $sitemap = null,
        public ?HomeHandler $home = null,
        public ?DownloadsHandler $downloads = null,
        public ?ServerFeaturesHandler $features = null,
        public ?ServerCommandsHandler $commands = null,
    ) {
    }
}
