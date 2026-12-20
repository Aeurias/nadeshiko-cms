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

/**
 * Character dump tool (`.pdump write $filename $playerNameOrGUID`,
 * `.pdump load $filename $account [$characterName]`).
 *
 * Ownership is checked against the characters database before
 * any command string exists: the named character must belong
 * to the acting account. A missing character and someone
 * else's character get the identical generic refusal, and the
 * command uses the stored name from that database row, never
 * the caller's spelling. The dump file is written on the
 * worldserver filesystem under a filename the gateway derives
 * from the stored name; this tool returns the raw reply only.
 */
final class CharacterDumpTool
{
    public function __construct(
        private readonly CharacterRepositoryInterface $characters,
        private readonly SoapGateway $gateway,
    ) {
    }

    public function dump(int $actorAccountId, string $characterName): string
    {
        $character = $this->ownedCharacter($actorAccountId, $characterName);

        return $this->gateway->characterDump($actorAccountId, $character->name);
    }

    /**
     * Admin transfer only: load a dump onto a character without
     * an ownership check, because the acting admin is not the
     * character owner. Callers must gate this behind the admin
     * authorisation and offline checks (AdminOpsHandler does).
     *
     * `.pdump load` takes the destination account, so it is read
     * from the character row rather than from the acting admin.
     */
    public function load(int $actorAccountId, string $fileName, string $characterName): string
    {
        $character = $this->characters->findByName($characterName);
        if ($character === null) {
            throw new ToolAccessException('Character not found.');
        }

        return $this->gateway->pdumpLoad($actorAccountId, $fileName, $character->accountId, $character->name);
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
