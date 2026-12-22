<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Wiring;

use App\App\Http\ArmorySearchHandler;
use App\App\Http\AuthPageRenderer;
use App\App\Http\CharacterDetailHandler;
use App\App\Http\GuildViewerHandler;
use App\App\Http\HttpSupport;
use App\App\Http\OnlinePlayerList;
use App\App\Http\ProfileSessionResolver;
use App\Characters\BotExclusionService;
use App\Characters\CharacterRepositoryInterface;
use App\Leaderboard\LeaderboardRepositoryInterface;
use App\Settings\SiteSettingsService;

final readonly class ArmoryHandlerWiring
{
    public function __construct(
        private ProfileSessionResolver $profileResolver,
        private CharacterRepositoryInterface $characters,
        private ?BotExclusionService $bots,
        private AuthPageRenderer $pages,
        private SiteSettingsService $settings,
        private HttpSupport $http,
        private LeaderboardRepositoryInterface $boards,
    ) {
    }

    public function characterDetail(): CharacterDetailHandler
    {
        return new CharacterDetailHandler(
            $this->profileResolver,
            $this->characters,
            $this->bots,
            $this->pages,
            $this->settings,
        );
    }

    public function guildViewer(): GuildViewerHandler
    {
        return new GuildViewerHandler(
            $this->profileResolver,
            $this->characters,
            $this->bots,
            $this->pages,
            $this->settings,
            $this->boards,
            new OnlinePlayerList(),
        );
    }

    public function search(): ArmorySearchHandler
    {
        return new ArmorySearchHandler(
            $this->profileResolver,
            $this->characters,
            $this->bots,
            $this->pages,
            $this->settings,
            $this->http,
        );
    }
}
