<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Leaderboard;

use DateTimeImmutable;

/**
 * Snapshot storage. replaceBoard() is delete+insert in ONE
 * transaction per board: readers never see a half-built board,
 * a failed build leaves the old one standing, other boards
 * untouched. Per-board atomicity only - cross-board atomic
 * publication does not exist here. See the builder header.
 */
interface LeaderboardRepositoryInterface
{
    /**
     * Replace one whole board with the given entries, stamped
     * with the build time. Every entry must already carry the
     * same board key. An empty entry list clears the board.
     *
     * @param list<LeaderboardEntryRecord> $entries
     */
    public function replaceBoard(string $boardKey, array $entries, DateTimeImmutable $builtAt): void;

    /**
     * List one board, highest score first, then earliest
     * achieved_at first, then lowest character guid first so the
     * order is stable. Implementations cap the limit at 100
     * rows, the snapshot size. An unknown board key gives an
     * empty list.
     *
     * @return list<LeaderboardEntryRecord>
     */
    public function listBoard(string $boardKey, int $limit = 100): array;
}
