<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tool;

use App\Characters\CharacterRecord;
use App\Characters\CharacterRepositoryInterface;
use InvalidArgumentException;

/**
 * Player race change tool (`.character changefaction $player`).
 *
 * Ownership is checked against the characters database before
 * any command string exists: the named character must belong
 * to the acting account. A missing character and someone
 * else's character get the identical generic refusal, and the
 * command uses the stored name from that database row, never
 * the caller's spelling.
 *
 * Eligibility: the pinned upstream handler for changefaction
 * takes only the player identifier and sets the at-login
 * faction-change flag, with no target race argument; the
 * player picks a race of the opposite faction at next login.
 * A faction change therefore always flips faction and can
 * never be a same-faction no-op, so the eligibility check is
 * that the stored race belongs to a known faction:
 * Alliance races 1 (Human), 3 (Dwarf), 4 (Night Elf),
 * 7 (Gnome) and 11 (Draenei); Horde races 2 (Orc),
 * 5 (Undead), 6 (Tauren), 8 (Troll) and 10 (Blood Elf). The
 * race ids match the RACE_NAMES maps already used by the
 * armory handlers, and upstream ChrRaces carries the faction
 * per race (TeamID 7 Alliance, 1 Horde). A character whose
 * race is in neither set has no opposite faction to change
 * to and is rejected as invalid. The separate upstream
 * `.character changerace` command (same-faction race change)
 * is not used by this tool.
 */
final class RaceChangeTool
{
    /**
     * @var array<int, string> Race id to faction. The value is
     * only used to prove the opposite faction exists.
     */
    private const RACE_FACTIONS = [
        1 => 'alliance',
        3 => 'alliance',
        4 => 'alliance',
        7 => 'alliance',
        11 => 'alliance',
        2 => 'horde',
        5 => 'horde',
        6 => 'horde',
        8 => 'horde',
        10 => 'horde',
    ];

    public function __construct(
        private readonly CharacterRepositoryInterface $characters,
        private readonly SoapGateway $gateway,
    ) {
    }

    public function changeRace(int $actorAccountId, string $characterName): string
    {
        $character = $this->ownedCharacter($actorAccountId, $characterName);

        if (!isset(self::RACE_FACTIONS[$character->raceId])) {
            throw new InvalidArgumentException('Invalid character.');
        }

        return $this->gateway->factionChange($actorAccountId, $character->name);
    }

    private function ownedCharacter(int $actorAccountId, string $characterName): CharacterRecord
    {
        $character = $this->characters->findByName($characterName);
        if ($character === null || $character->accountId !== $actorAccountId) {
            throw new ToolAccessException('Character not found for this account.');
        }

        return $character;
    }
}
