<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Wiring;

use App\App\Http\ArmoryCharacterHandler;
use App\App\Http\ArmorySearchHandler;
use App\App\Http\AuthPageRenderer;
use App\App\Http\CharacterDetailHandler;
use App\App\Http\GuildViewerHandler;
use App\App\Http\HttpSupport;
use App\App\Http\OnlinePlayerList;
use App\App\Http\ProfileSessionResolver;
use App\App\Http\Support\ArmoryVisibilityGate;
use App\App\Wiring\ArmoryWiring;
use App\Armory\Armory;
use App\Armory\ArmoryCharacterRepositoryInterface;
use App\Armory\ArmoryDbc;
use Closure;
use PDO;
use App\Characters\BotExclusionService;
use App\Characters\CharacterRepositoryInterface;
use App\Leaderboard\LeaderboardRepositoryInterface;
use App\Settings\SiteSettingsService;

final readonly class ArmoryHandlerWiring
{
    private ArmoryVisibilityGate $gate;

    /**
     * @param null|Closure(): PDO $worldFactory Lazy world connection; the
     *        composition root supplies it so this layer never references
     *        the Database layer directly.
     */
    public function __construct(
        private ProfileSessionResolver $profileResolver,
        private CharacterRepositoryInterface $characters,
        private ?BotExclusionService $bots,
        private AuthPageRenderer $pages,
        private SiteSettingsService $settings,
        private HttpSupport $http,
        private LeaderboardRepositoryInterface $boards,
        private ?OnlinePlayerList $onlinePlayers = null,
        private ?Closure $worldFactory = null,
        ?ArmoryVisibilityGate $gate = null,
        /**
         * @var null|Closure(Armory, ArmoryDbc): ArmoryCharacterRepositoryInterface
         *      Builds the armory repository; the composition root supplies it
         *      so this layer never names a concrete PDO adapter.
         */
        private ?Closure $armoryRepositoryFactory = null,
    ) {
        $this->gate = $gate ?? new ArmoryVisibilityGate($profileResolver, $settings);
    }

    public function characterDetail(): CharacterDetailHandler
    {
        return new CharacterDetailHandler(
            $this->profileResolver,
            $this->characters,
            $this->bots,
            $this->pages,
            $this->settings,
            $this->gate,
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
            $this->onlinePlayers ?? new OnlinePlayerList(),
            $this->http,
            $this->gate,
        );
    }

    public function characterPage(PDO $characters, ?PDO $auth): ArmoryCharacterHandler
    {
        if ($this->worldFactory === null) {
            throw new \LogicException('The armory world connection factory was not wired.');
        }
        if ($this->armoryRepositoryFactory === null) {
            throw new \LogicException('The armory repository factory was not wired.');
        }

        return ArmoryWiring::create(
            $this->pages,
            $characters,
            $this->worldFactory,
            $this->armoryRepositoryFactory,
            $auth,
            $this->profileResolver,
            $this->settings,
            $this->bots,
            $this->http,
            $this->gate,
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
            $this->gate,
        );
    }
}
