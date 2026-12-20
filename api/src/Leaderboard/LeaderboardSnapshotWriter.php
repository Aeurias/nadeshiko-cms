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
 * Writes one finished board and reports its stored row count.
 *
 * Every board of one build shares the same builtAt timestamp, so the
 * timestamp is held here instead of being passed through each
 * builder.
 */
final readonly class LeaderboardSnapshotWriter
{
    public function __construct(
        private LeaderboardRepositoryInterface $snapshots,
        private DateTimeImmutable $builtAt,
    ) {
    }

    /**
     * @param list<LeaderboardEntryRecord> $entries
     */
    public function replace(string $boardKey, array $entries): int
    {
        $this->snapshots->replaceBoard($boardKey, $entries, $this->builtAt);

        return count($entries);
    }
}
