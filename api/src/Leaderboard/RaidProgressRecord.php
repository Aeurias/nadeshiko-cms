<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Leaderboard;

/**
 * Deepest raid tier reached by one character, with the earliest
 * achievement date that reached it.
 *
 * character_achievement.date is an unsigned Unix timestamp, verified
 * against acore_characters_test information_schema.
 */
final readonly class RaidProgressRecord
{
    public function __construct(
        public int $guid,
        public int $accountId,
        public string $name,
        public ?int $guildId,
        public int $tier,
        public int $earliest,
    ) {
    }

    public function isDeeperOrEarlier(self $other): bool
    {
        if ($this->tier !== $other->tier) {
            return $this->tier > $other->tier;
        }

        if ($this->earliest !== $other->earliest) {
            return $this->earliest < $other->earliest;
        }

        return $this->guid < $other->guid;
    }

    public function withDeepest(int $tier, int $earliest): self
    {
        return new self(
            guid: $this->guid,
            accountId: $this->accountId,
            name: $this->name,
            guildId: $this->guildId,
            tier: $tier,
            earliest: $earliest,
        );
    }

    public function withEarliest(int $earliest): self
    {
        return $this->withDeepest($this->tier, $earliest);
    }

    /**
     * Deepest tier first, then earliest date, matching the board order.
     */
    public static function compareDepth(self $left, self $right): int
    {
        $byTier = $right->tier <=> $left->tier;
        if ($byTier !== 0) {
            return $byTier;
        }

        return $left->earliest <=> $right->earliest;
    }

    public function toEntry(string $boardKey, int $scoreMultiplier): LeaderboardEntryRecord
    {
        return new LeaderboardEntryRecord(
            boardKey: $boardKey,
            characterGuid: $this->guid,
            accountId: $this->accountId,
            guildId: $this->guildId,
            characterName: $this->name,
            score: $this->tier * $scoreMultiplier,
            achievedAt: self::formatTimestamp($this->earliest),
        );
    }

    private static function formatTimestamp(int $timestamp): ?string
    {
        if ($timestamp <= 0) {
            return null;
        }

        return gmdate('Y-m-d H:i:s', $timestamp);
    }
}
