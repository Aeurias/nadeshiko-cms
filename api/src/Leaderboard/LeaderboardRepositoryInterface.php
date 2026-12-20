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
 * Leaderboard snapshot storage in wow_cms.
 *
 * Replace-per-board semantics: replaceBoard() deletes every row
 * for the board key and inserts the new entries inside one
 * transaction, so readers never see a half-built board and a
 * failed build leaves the previous snapshot in place. Other
 * boards are never touched.
 *
 * Implementations must use prepared statements.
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
