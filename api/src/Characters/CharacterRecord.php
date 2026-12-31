<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Characters;

use InvalidArgumentException;
use UnexpectedValueException;

/**
 * One characters row. No guildid column exists: guildId and
 * guildRank (0 = leader) come from the guild_member join and
 * are null when guildless. Mapping checked against the test DB.
 */
final readonly class CharacterRecord
{
    public function __construct(
        public int $guid,
        public int $accountId,
        public string $name,
        public int $level,
        public int $classId,
        public int $raceId,
        public int $gender,
        public ?int $guildId,
        public bool $online,
        public int $totalTimeSeconds,
        public ?int $guildRank = null,
        public int $atLogin = 0,
        public ?int $zoneId = null,
        public ?int $mapId = null,
        public ?float $positionX = null,
        public ?float $positionY = null,
        public ?string $guildRankName = null,
    ) {
        self::assertPositiveCharacterAndAccountIds($this->guid, $this->accountId);
        self::assertNonEmptyName($this->name);
        self::assertPositiveGuildIdWhenSet($this->guildId);
        self::assertNonNegativeGuildRankWhenSet($this->guildRank);
        self::assertNonNegativeNumericValues(
            $this->level,
            $this->classId,
            $this->raceId,
            $this->gender,
            $this->totalTimeSeconds,
            $this->atLogin,
        );
    }

    private static function assertPositiveCharacterAndAccountIds(int $guid, int $accountId): void
    {
        if (min($guid, $accountId) < 1) {
            throw new InvalidArgumentException('Character and account ids must be positive.');
        }
    }

    private static function assertNonEmptyName(string $name): void
    {
        if ($name === '') {
            throw new InvalidArgumentException('Character name must not be empty.');
        }
    }

    private static function assertPositiveGuildIdWhenSet(?int $guildId): void
    {
        if ($guildId !== null && $guildId < 1) {
            throw new InvalidArgumentException('Character guild id must be positive when set.');
        }
    }

    private static function assertNonNegativeGuildRankWhenSet(?int $guildRank): void
    {
        if ($guildRank !== null && $guildRank < 0) {
            throw new InvalidArgumentException('Character guild rank must not be negative when set.');
        }
    }

    private static function assertNonNegativeNumericValues(
        int $level,
        int $classId,
        int $raceId,
        int $gender,
        int $totalTimeSeconds,
        int $atLogin = 0,
    ): void {
        if (min($level, $classId, $raceId, $gender, $totalTimeSeconds, $atLogin) < 0) {
            throw new InvalidArgumentException('Character numeric values must not be negative.');
        }
    }

    /**
     * Hydrate one record from an associative PDO row.
     *
     * Rows use aliased keys (see constructor call below). Ints may
     * arrive as strings. Missing guild_id means guildless, missing
     * guild_rank means no rank read, missing at_login means none.
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            guid: self::rowInt($row, 'guid'),
            accountId: self::rowInt($row, 'account_id'),
            name: self::rowString($row, 'name'),
            level: self::rowInt($row, 'level'),
            classId: self::rowInt($row, 'class_id'),
            raceId: self::rowInt($row, 'race_id'),
            gender: self::rowInt($row, 'gender'),
            guildId: self::rowNullableInt($row, 'guild_id'),
            online: self::rowBool($row, 'online'),
            totalTimeSeconds: self::rowInt($row, 'total_time_seconds'),
            guildRank: self::rowNullableInt($row, 'guild_rank'),
            atLogin: array_key_exists('at_login', $row) ? self::rowInt($row, 'at_login') : 0,
            zoneId: array_key_exists('zone_id', $row) ? self::rowNullableInt($row, 'zone_id') : null,
            mapId: array_key_exists('map_id', $row) ? self::rowNullableInt($row, 'map_id') : null,
            positionX: array_key_exists('position_x', $row) ? self::rowNullableFloat($row, 'position_x') : null,
            positionY: array_key_exists('position_y', $row) ? self::rowNullableFloat($row, 'position_y') : null,
            guildRankName: array_key_exists('guild_rank_name', $row) && $row['guild_rank_name'] !== null ? (string) $row['guild_rank_name'] : null,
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

        if (is_bool($value)) {
            return (int) $value;
        }

        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }

        throw new UnexpectedValueException('Expected an integer value for character column ' . $key . '.');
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
    private static function rowNullableFloat(array $row, string $key): ?float
    {
        if (!array_key_exists($key, $row) || $row[$key] === null) {
            return null;
        }

        $value = $row[$key];
        if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) {
            return (float) $value;
        }

        throw new UnexpectedValueException('Expected a numeric value for character column ' . $key . '.');
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function rowBool(array $row, string $key): bool
    {
        $value = $row[$key] ?? null;
        if (is_bool($value)) {
            return $value;
        }

        return self::rowInt($row, $key) !== 0;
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

        throw new UnexpectedValueException('Expected a string value for character column ' . $key . '.');
    }
}
