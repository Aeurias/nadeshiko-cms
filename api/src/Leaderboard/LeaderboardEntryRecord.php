<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Leaderboard;

use DateTimeImmutable;
use InvalidArgumentException;
use UnexpectedValueException;

/**
 * One row of a leaderboard snapshot, as stored in wow_cms by
 * database/017_leaderboard_snapshots.sql.
 *
 * characterGuid, accountId, guildId and characterName are plain
 * copies read from acore_characters at build time. There is no
 * foreign key to the game databases: they live in separate
 * databases. Score meaning is board-specific and documented in
 * LeaderboardBuilderService. achievedAt is a stored
 * 'Y-m-d H:i:s' UTC string, or null where the board has no
 * meaningful achievement date.
 */
final readonly class LeaderboardEntryRecord
{
    public const string BOARD_LEVEL = 'level';

    public const string BOARD_ACHIEVEMENT_COUNT = 'achievement_count';

    public const string BOARD_RAID_PROGRESSION = 'raid_progression';

    public const string BOARD_GUILD_DEPTH = 'guild_depth';

    public function __construct(
        public string $boardKey,
        public int $characterGuid,
        public int $accountId,
        public ?int $guildId,
        public string $characterName,
        public int $score,
        public ?string $achievedAt,
    ) {
        self::assertValidBoardKey($this->boardKey);
        self::assertPositiveCharacterAndAccountIds($this->characterGuid, $this->accountId);
        self::assertPositiveGuildIdWhenSet($this->guildId);
        self::assertCharacterName($this->characterName);
        self::assertNonNegativeScore($this->score);
        self::assertAchievedAtFormat($this->achievedAt);
    }

    private static function assertValidBoardKey(string $boardKey): void
    {
        if (preg_match('/\A[a-z][a-z0-9_]{0,31}\z/', $boardKey) !== 1) {
            throw new InvalidArgumentException('Leaderboard board key must be 1 to 32 lowercase letters, digits or underscores.');
        }
    }

    private static function assertPositiveCharacterAndAccountIds(int $guid, int $accountId): void
    {
        if (min($guid, $accountId) < 1) {
            throw new InvalidArgumentException('Leaderboard character and account ids must be positive.');
        }
    }

    private static function assertPositiveGuildIdWhenSet(?int $guildId): void
    {
        if ($guildId !== null && $guildId < 1) {
            throw new InvalidArgumentException('Leaderboard guild id must be positive when set.');
        }
    }

    private static function assertCharacterName(string $name): void
    {
        $length = mb_strlen($name, 'UTF-8');
        if ($length < 1 || $length > 12) {
            throw new InvalidArgumentException('Leaderboard character name must be 1 to 12 characters.');
        }
    }

    private static function assertNonNegativeScore(int $score): void
    {
        if ($score < 0) {
            throw new InvalidArgumentException('Leaderboard score must not be negative.');
        }
    }

    private static function assertAchievedAtFormat(?string $achievedAt): void
    {
        if ($achievedAt === null) {
            return;
        }

        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $achievedAt);
        if ($parsed === false || $parsed->format('Y-m-d H:i:s') !== $achievedAt) {
            throw new InvalidArgumentException('Leaderboard achieved_at must be a Y-m-d H:i:s datetime or null.');
        }
    }

    /**
     * Hydrate one record from an associative PDO row.
     *
     * The repository aliases every selected column to the keys
     * used here: board_key, character_guid, account_id, guild_id,
     * character_name, score and achieved_at. Integer values may
     * arrive as int or as a numeric string, depending on the PDO
     * driver settings. A built_at key, when present, is ignored:
     * it describes the snapshot build, not this entry.
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            boardKey: self::rowString($row, 'board_key'),
            characterGuid: self::rowInt($row, 'character_guid'),
            accountId: self::rowInt($row, 'account_id'),
            guildId: self::rowNullableInt($row, 'guild_id'),
            characterName: self::rowString($row, 'character_name'),
            score: self::rowInt($row, 'score'),
            achievedAt: self::rowNullableString($row, 'achieved_at'),
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function rowInt(array $row, string $key): int
    {
        $value = $row[$key] ?? null;
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }

        throw new UnexpectedValueException('Expected an integer value for leaderboard column ' . $key . '.');
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function rowNullableInt(array $row, string $key): ?int
    {
        if (!array_key_exists($key, $row)) {
            return null;
        }

        if ($row[$key] === null) {
            return null;
        }

        return self::rowInt($row, $key);
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function rowString(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        if (is_string($value)) {
            return $value;
        }

        if (is_int($value)) {
            return (string) $value;
        }

        throw new UnexpectedValueException('Expected a string value for leaderboard column ' . $key . '.');
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function rowNullableString(array $row, string $key): ?string
    {
        if (!array_key_exists($key, $row)) {
            return null;
        }

        if ($row[$key] === null) {
            return null;
        }

        return self::rowString($row, $key);
    }
}
