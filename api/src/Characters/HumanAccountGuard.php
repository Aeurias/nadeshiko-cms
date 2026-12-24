<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Characters;

use PDO;

/**
 * Keeps characters on accounts that people have actually used out
 * of the untrusted LLM identity source.
 *
 * llm_bot_identities is a game-mod table that mixes bots with real
 * players, so a character named there is only excluded when its
 * owning account has never signed in (acore_auth.account.last_login
 * is NULL). Playerbot accounts are logged in by the world server
 * itself and keep a NULL last_login, while any human sign-in records
 * one, so the check errs towards showing a player.
 *
 * Without an auth connection nothing can be proven to be a bot, so
 * every character is dropped and the LLM source excludes nobody.
 */
final class HumanAccountGuard
{
    public function __construct(
        private readonly PDO $charactersPdo,
        private readonly ?PDO $authPdo = null,
    ) {
    }

    /**
     * @param list<int> $guids
     *
     * @return list<int>
     */
    public function charactersOnNeverSignedInAccounts(array $guids): array
    {
        if ($guids === [] || $this->authPdo === null) {
            return [];
        }

        $marks = implode(',', array_fill(0, count($guids), '?'));
        $statement = $this->charactersPdo->prepare(
            "SELECT guid, account FROM characters WHERE guid IN ({$marks})",
        );
        $statement->execute($guids);
        $accountByGuid = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $accountByGuid[(int) $row['guid']] = (int) $row['account'];
        }
        if ($accountByGuid === []) {
            return [];
        }

        $accounts = array_values(array_unique($accountByGuid));
        $accountMarks = implode(',', array_fill(0, count($accounts), '?'));
        $statement = $this->authPdo->prepare(
            "SELECT id FROM account WHERE id IN ({$accountMarks}) AND last_login IS NOT NULL",
        );
        $statement->execute($accounts);
        $signedIn = array_fill_keys(array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN)), true);

        return array_values(array_filter(
            $guids,
            static fn (int $guid): bool => !isset($signedIn[$accountByGuid[$guid] ?? 0]),
        ));
    }
}
