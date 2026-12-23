<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Leaderboard;

use App\Characters\BotExclusionService;
use Closure;
use Throwable;

/**
 * Account and character ids kept off every leaderboard.
 *
 * Bot lists stay fail-closed because they are the authoritative
 * operator decision on which accounts are bots. Staff exclusion is
 * advisory: the boards stay useful without it, so an unavailable
 * acore_auth must not fail the build. Every character on a staff
 * account is dropped, not just one character, because exclusion is
 * by account id, per the owner decision.
 */
final readonly class LeaderboardExclusions
{
    /**
     * @param array<int, true> $accountIds
     * @param array<int, true> $characterGuids
     */
    private function __construct(
        private array $accountIds,
        private array $characterGuids,
    ) {
    }

    /**
     * @param (Closure(string): void)|null $warn
     */
    public static function collect(
        BotExclusionService $bots,
        StaffAccountRepositoryInterface $staff,
        ?Closure $warn,
    ): self {
        return new self(
            $bots->excludedAccountIdSetFor('leaderboards') + self::staffAccountIdSet($staff, $warn),
            $bots->excludedCharacterGuidSetFor('leaderboards'),
        );
    }

    public function excludes(int $accountId, int $guid): bool
    {
        return isset($this->accountIds[$accountId]) || isset($this->characterGuids[$guid]);
    }

    /**
     * On failure one line naming only the exception class goes to
     * STDERR: the driver message can carry connection details and is
     * never printed.
     *
     * @param (Closure(string): void)|null $warn
     *
     * @return array<int, true>
     */
    private static function staffAccountIdSet(StaffAccountRepositoryInterface $staff, ?Closure $warn): array
    {
        try {
            $accountIds = $staff->staffAccountIds();
        } catch (Throwable $exception) {
            self::warn($warn, 'Leaderboard build: staff exclusion skipped (' . $exception::class . ').');

            return [];
        }

        $set = [];
        foreach ($accountIds as $accountId) {
            $set[$accountId] = true;
        }

        return $set;
    }

    /**
     * @param (Closure(string): void)|null $warn
     */
    private static function warn(?Closure $warn, string $message): void
    {
        if ($warn !== null) {
            $warn($message);

            return;
        }

        fwrite(STDERR, $message . PHP_EOL);
    }
}
