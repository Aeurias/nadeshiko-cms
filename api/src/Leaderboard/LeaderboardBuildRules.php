<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Leaderboard;

/**
 * Numeric limits and score weights shared by the board builders.
 *
 * LeaderboardBuilderService re-exports these as public constants,
 * so the read side keeps one source of truth for score decoding.
 */
final class LeaderboardBuildRules
{
    public const int CANDIDATE_LIMIT = 500;

    public const int BOARD_LIMIT = 100;

    public const int LEVEL_SCORE_MULTIPLIER = 1_000_000_000;

    public const int RAID_TIER_SCORE_MULTIPLIER = 1000;
}
