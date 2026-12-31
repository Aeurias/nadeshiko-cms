<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Armory;

/**
 * Read-side armory character data. Read-only, no joins across
 * databases pretending to be one query. Stats come from
 * character_stats as last saved - empty table means empty panel,
 * not a licence to invent numbers.
 */
interface ArmoryCharacterRepositoryInterface
{
    /**
     * @return array<string, mixed>|null
     */
    public function find(string|int $character): ?array;

    /**
     * @return list<array<string, mixed>>
     */
    public function equipment(int $guid): array;

    /**
     * @return list<array{talentGroup: int, glyphs: list<array{id: int, slot: int}>}>
     */
    public function glyphs(int $guid): array;

    /**
     * @return array{0: list<int>, 1: list<int>}
     */
    public function talents(int $guid): array;

    /**
     * @return array<string, int>
     */
    public function earnedAchievements(int $guid): array;

    /**
     * Computed character stats as the worldserver last saved them.
     *
     * @return array<string, mixed>|null
     */
    public function characterStats(int $guid): ?array;
}
