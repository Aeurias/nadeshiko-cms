<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Wiring;

use App\App\Http\AuthPageRenderer;
use App\App\Http\LeaderboardsHandler;
use App\App\Http\ProfileSessionResolver;
use App\Characters\CharacterRepositoryInterface;
use App\Leaderboard\LeaderboardRepositoryInterface;

final readonly class LeaderboardsHandlerWiring
{
    public function __construct(
        private ProfileSessionResolver $profileResolver,
        private LeaderboardRepositoryInterface $boards,
        private AuthPageRenderer $pages,
        private ?CharacterRepositoryInterface $characters = null,
    ) {
    }

    public function handler(): LeaderboardsHandler
    {
        return new LeaderboardsHandler(
            $this->profileResolver,
            $this->boards,
            $this->pages,
            $this->characters,
        );
    }
}
