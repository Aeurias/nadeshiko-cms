<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Characters;

use App\Characters\CharacterRecord;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class CharacterRecordTest extends TestCase
{
    public function testFromRowMapsIntegerAndStringValues(): void
    {
        $record = CharacterRecord::fromRow([
            'guid' => '900001',
            'account_id' => 42,
            'name' => 'Fixtureone',
            'level' => '80',
            'class_id' => 1,
            'race_id' => '1',
            'gender' => 0,
            'guild_id' => null,
            'online' => 1,
            'total_time_seconds' => '3600',
        ]);

        self::assertSame(900001, $record->guid);
        self::assertSame(42, $record->accountId);
        self::assertSame('Fixtureone', $record->name);
        self::assertSame(80, $record->level);
        self::assertSame(1, $record->classId);
        self::assertSame(1, $record->raceId);
        self::assertSame(0, $record->gender);
        self::assertNull($record->guildId);
        self::assertTrue($record->online);
        self::assertSame(3600, $record->totalTimeSeconds);
    }

    public function testFromRowMapsGuildMembershipAndOfflineFlag(): void
    {
        $record = CharacterRecord::fromRow([
            'guid' => 900002,
            'account_id' => 42,
            'name' => 'Fixturetwo',
            'level' => 10,
            'class_id' => 4,
            'race_id' => 2,
            'gender' => 1,
            'guild_id' => '7',
            'online' => '0',
            'total_time_seconds' => 600,
        ]);

        self::assertSame(7, $record->guildId);
        self::assertFalse($record->online);
    }

    public function testFromRowMapsGuildRankAndTreatsMissingRankAsNull(): void
    {
        $baseRow = [
            'guid' => 900004,
            'account_id' => 42,
            'name' => 'Fixturefour',
            'level' => 80,
            'class_id' => 8,
            'race_id' => 10,
            'gender' => 1,
            'guild_id' => 7,
            'online' => true,
            'total_time_seconds' => 120,
        ];

        $ranked = CharacterRecord::fromRow(array_merge($baseRow, ['guild_rank' => '3']));
        self::assertSame(3, $ranked->guildRank);

        $leader = CharacterRecord::fromRow(array_merge($baseRow, ['guild_rank' => 0]));
        self::assertSame(0, $leader->guildRank);

        $missing = CharacterRecord::fromRow($baseRow);
        self::assertNull($missing->guildRank);

        $nullRank = CharacterRecord::fromRow(array_merge($baseRow, ['guild_rank' => null]));
        self::assertNull($nullRank->guildRank);

        $constructed = new CharacterRecord(
            guid: 900005,
            accountId: 42,
            name: 'Fixturefive',
            level: 1,
            classId: 1,
            raceId: 1,
            gender: 0,
            guildId: null,
            online: false,
            totalTimeSeconds: 0,
        );
        self::assertNull($constructed->guildRank);
    }

    public function testFromRowTreatsMissingGuildIdAsNoGuild(): void
    {
        $record = CharacterRecord::fromRow([
            'guid' => 900003,
            'account_id' => 42,
            'name' => 'Fixturethree',
            'level' => 1,
            'class_id' => 1,
            'race_id' => 1,
            'gender' => 0,
            'online' => false,
            'total_time_seconds' => 0,
        ]);

        self::assertNull($record->guildId);
        self::assertFalse($record->online);
    }

    public function testFromRowRejectsMissingRequiredColumn(): void
    {
        $this->expectException(UnexpectedValueException::class);

        CharacterRecord::fromRow([
            'guid' => 900001,
            'account_id' => 42,
            'name' => 'Fixtureone',
            'class_id' => 1,
            'race_id' => 1,
            'gender' => 0,
            'guild_id' => null,
            'online' => 1,
            'total_time_seconds' => 3600,
        ]);
    }

    public function testFromRowRejectsNonNumericIntegerColumn(): void
    {
        $this->expectException(UnexpectedValueException::class);

        CharacterRecord::fromRow([
            'guid' => 900001,
            'account_id' => 42,
            'name' => 'Fixtureone',
            'level' => 'eighty',
            'class_id' => 1,
            'race_id' => 1,
            'gender' => 0,
            'guild_id' => null,
            'online' => 1,
            'total_time_seconds' => 3600,
        ]);
    }

    public function testConstructorRejectsInvalidValues(): void
    {
        $validRow = [
            'guid' => 900001,
            'account_id' => 42,
            'name' => 'Fixtureone',
            'level' => 80,
            'class_id' => 1,
            'race_id' => 1,
            'gender' => 0,
            'guild_id' => null,
            'online' => true,
            'total_time_seconds' => 3600,
        ];

        $invalidOverrides = [
            'guid' => ['guid' => 0],
            'account_id' => ['account_id' => 0],
            'name' => ['name' => ''],
            'level' => ['level' => -1],
            'class_id' => ['class_id' => -1],
            'race_id' => ['race_id' => -1],
            'gender' => ['gender' => -1],
            'guild_id' => ['guild_id' => 0],
            'guild_rank' => ['guild_rank' => -1],
            'total_time_seconds' => ['total_time_seconds' => -1],
        ];

        foreach ($invalidOverrides as $label => $override) {
            try {
                CharacterRecord::fromRow(array_merge($validRow, $override));
                self::fail('Invalid character value must be rejected: ' . $label);
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
