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
 * `.character changefaction $player`. Ownership is checked
 * first. Missing and someone else's character get the same refusal.
 * The stored name goes in the command, not the caller's spelling.
 * Upstream only sets a flag: the player picks the new race at
 * next login, so this always changes faction. Unknown race ids
 * are rejected. `.character changerace` is a different command.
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
