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
 * Keeps staff accounts out of the bot exclusion sources.
 *
 * account_access rows mark staff on the auth database, and a bot
 * identity table can name their characters by mistake. Excluding
 * such an identity would hide the operator from boards, the armory
 * and the online count, so staff accounts and their characters are
 * filtered before any exclusion is written. Without an auth
 * connection nothing is filtered (tests and unwired runs).
 */
final class StaffAccountGuard
{
    public function __construct(
        private readonly PDO $charactersPdo,
        private readonly ?PDO $authPdo = null,
    ) {
    }

    /**
     * @param array{characters: list<int>, accounts: list<int>} $lists
     *
     * @return array{characters: list<int>, accounts: list<int>}
     */
    public function filter(array $lists): array
    {
        $staffAccounts = $this->staffAccountIdSet();
        if ($staffAccounts === []) {
            return $lists;
        }

        return [
            'characters' => $this->charactersOutsideAccounts($lists['characters'], $staffAccounts),
            'accounts' => array_values(array_filter(
                $lists['accounts'],
                static fn (int $accountId): bool => !isset($staffAccounts[$accountId]),
            )),
        ];
    }

    /**
     * Staff account ids, for retiring rows a bot source already
     * seeded before the guard existed.
     *
     * @return list<int>
     */
    public function staffAccountIds(): array
    {
        return array_keys($this->staffAccountIdSet());
    }

    /**
     * Character guids with any staff-owned character removed.
     *
     * @param list<int> $guids
     *
     * @return list<int>
     */
    public function charactersOutsideStaff(array $guids): array
    {
        return $this->filter(['characters' => $guids, 'accounts' => []])['characters'];
    }

    /**
     * Account ids with any staff account removed.
     *
     * @param list<int> $accountIds
     *
     * @return list<int>
     */
    public function accountsOutsideStaff(array $accountIds): array
    {
        return $this->filter(['characters' => [], 'accounts' => $accountIds])['accounts'];
    }

    /**
     * Every character guid owned by a staff account.
     *
     * @return list<int>
     */
    public function staffCharacterGuids(): array
    {
        return array_keys($this->staffCharacterGuidSet($this->staffAccountIdSet()));
    }

    /**
     * Staff account ids from the auth database.
     *
     * account_access holds one row per account and realm, so the ids
     * are deduplicated. AzerothCore has no gmlevel column on account.
     *
     * @return array<int, true>
     */
    private function staffAccountIdSet(): array
    {
        if ($this->authPdo === null) {
            return [];
        }

        $statement = $this->authPdo->prepare('SELECT DISTINCT id FROM account_access WHERE gmlevel > 0');
        $statement->execute();

        $set = [];
        foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $value) {
            $accountId = BotSourceIds::positiveIntOrNull($value);
            if ($accountId !== null) {
                $set[$accountId] = true;
            }
        }

        return $set;
    }

    /**
     * @param list<int>        $guids
     * @param array<int, true> $staffAccounts
     *
     * @return list<int>
     */
    private function charactersOutsideAccounts(array $guids, array $staffAccounts): array
    {
        if ($guids === []) {
            return [];
        }

        $staffGuids = $this->staffCharacterGuidSet($staffAccounts);

        return array_values(array_filter($guids, static fn (int $guid): bool => !isset($staffGuids[$guid])));
    }

    /**
     * @param array<int, true> $staffAccounts
     *
     * @return array<int, true>
     */
    private function staffCharacterGuidSet(array $staffAccounts): array
    {
        if ($staffAccounts === []) {
            return [];
        }

        $statement = $this->charactersPdo->prepare(
            'SELECT guid FROM characters WHERE account IN ('
            . implode(',', array_fill(0, count($staffAccounts), '?'))
            . ')',
        );
        $statement->execute(array_keys($staffAccounts));

        $staffGuids = [];
        foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $guid) {
            $value = BotSourceIds::positiveIntOrNull($guid);
            if ($value !== null) {
                $staffGuids[$value] = true;
            }
        }

        return $staffGuids;
    }
}
