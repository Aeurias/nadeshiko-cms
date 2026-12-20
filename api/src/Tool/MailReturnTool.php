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
 * Player mail return tool (`.mail return $player $mailId`).
 *
 * Ownership is checked against the characters database before
 * any command string exists: the named recipient character
 * must belong to the acting account. A missing character and
 * someone else's character get the identical generic refusal,
 * and the command uses the stored name from that database
 * row, never the caller's spelling. The worldserver also
 * checks that the mail belongs to this recipient.
 */
final class MailReturnTool
{
    public function __construct(
        private readonly CharacterRepositoryInterface $characters,
        private readonly SoapGateway $gateway,
    ) {
    }

    public function returnMail(int $actorAccountId, string $characterName, int $mailId): string
    {
        $character = $this->ownedCharacter($actorAccountId, $characterName);

        return $this->gateway->mailReturn($actorAccountId, $character->name, $mailId);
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
