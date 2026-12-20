<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Leaderboard;

use App\Leaderboard\LeaderboardEntryRecord;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class LeaderboardEntryRecordTest extends TestCase
{
    public function testFromRowRoundTripsSnapshotColumns(): void
    {
        $record = LeaderboardEntryRecord::fromRow([
            'board_key' => 'raid_progression',
            'character_guid' => '501',
            'account_id' => 42,
            'guild_id' => 77,
            'character_name' => 'Arthas',
            'score' => '4000',
            'achieved_at' => '2026-01-01 12:00:00',
            'built_at' => '2026-12-16 12:00:00',
        ]);

        self::assertSame('raid_progression', $record->boardKey);
        self::assertSame(501, $record->characterGuid);
        self::assertSame(42, $record->accountId);
        self::assertSame(77, $record->guildId);
        self::assertSame('Arthas', $record->characterName);
        self::assertSame(4000, $record->score);
        self::assertSame('2026-01-01 12:00:00', $record->achievedAt);
    }

    public function testNullGuildAndAchievedAtStayNull(): void
    {
        $record = LeaderboardEntryRecord::fromRow([
            'board_key' => 'level',
            'character_guid' => 502,
            'account_id' => 43,
            'guild_id' => null,
            'character_name' => 'Jaina',
            'score' => 79,
            'achieved_at' => null,
        ]);

        self::assertNull($record->guildId);
        self::assertNull($record->achievedAt);
    }

    public function testInvalidValuesAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new LeaderboardEntryRecord(
            boardKey: 'Level',
            characterGuid: 501,
            accountId: 42,
            guildId: null,
            characterName: 'Arthas',
            score: 1,
            achievedAt: null,
        );
    }

    public function testInvalidAchievedAtIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new LeaderboardEntryRecord(
            boardKey: 'level',
            characterGuid: 501,
            accountId: 42,
            guildId: null,
            characterName: 'Arthas',
            score: 1,
            achievedAt: '16 December 2026',
        );
    }
}
