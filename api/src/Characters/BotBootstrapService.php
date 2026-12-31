<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Characters;

use PDO;
use UnexpectedValueException;

/**
 * Seeds bot exclusions from named sources only. No guessing from
 * names or playtime: that hid real players once. Proper own goal.
 * llm_bot_identities is character-level only, and only for
 * accounts that never signed in. Never account-level.
 * Staff accounts are never excluded. preview() counts only.
 */
final class BotBootstrapService
{
    private const string SOURCE_LLM_IDENTITIES = 'llm_bot_identities';

    private const string SOURCE_AHBOT_ACCOUNTS = '_ahbot_accts';

    private const string SOURCE_OPERATOR_PLAYERBOTS = 'operator_playerbots';

    private const int ADDED_BY_MAX_LENGTH = 64;

    public function __construct(
        private readonly PDO $charactersPdo,
        private readonly BotExclusionRepositoryInterface $exclusions,
        private readonly ?PDO $authPdo = null,
    ) {
    }

    /**
     * Bot character guids from the LLM identity table.
     *
     * @return list<int>
     */
    public function collectFromLlmIdentities(): array
    {
        return $this->selectPositiveInts(
            'SELECT bot_guid AS bot_guid FROM llm_bot_identities',
            'bot_guid',
        );
    }

    /**
     * AH bot account ids from the operator AH bot table.
     *
     * @return list<int>
     */
    public function collectFromAhbotAccounts(): array
    {
        return $this->selectPositiveInts(
            'SELECT acct AS acct FROM _ahbot_accts',
            'acct',
        );
    }

    /**
     * Positive account ids from an operator playerbot list file.
     * One id per line; blanks and #-comments skipped. Anything else
     * must be a positive int or it throws - line number only, never
     * the contents. If an operator pastes a secret into this file,
     * we are not echoing it back at them.
     *
     * @return list<int>
     */
    public function collectPlayerbotIdsFromFile(string $path): array
    {
        return PlayerbotFileReader::read($path);
    }

    /**
     * Characters to add from the LLM identity table, and character
     * rows to retire from it, for one run. Account rows are always
     * retired separately: that source is never account-level.
     *
     * @return array{add: list<int>, retire: list<int>}
     */
    private function llmPlan(bool $includeLlmIdentities): array
    {
        if (!$includeLlmIdentities) {
            return [
                'add' => [],
                'retire' => $this->exclusions->excludedCharacterGuidsBySource(self::SOURCE_LLM_IDENTITIES),
            ];
        }

        $guids = $this->staffGuard()->charactersOutsideStaff($this->collectFromLlmIdentities());

        return [
            'add' => (new HumanAccountGuard($this->charactersPdo, $this->authPdo))
                ->charactersOnNeverSignedInAccounts($guids),
            'retire' => [],
        ];
    }

    private function staffGuard(): StaffAccountGuard
    {
        return new StaffAccountGuard($this->charactersPdo, $this->authPdo);
    }

    /**
     * Counts only, so a dry run reveals nothing about the ids.
     * `removed_llm_*` count the rows seeded from LLM identities that
     * an apply() would retire, and `removed_staff_rows` the same for
     * staff rows from any source.
     *
     * @return array{llm_characters: int, removed_llm_accounts: int, removed_llm_characters: int, removed_staff_rows: int, ahbot_accounts: int, operator_playerbots: int}
     */
    public function preview(?string $playerbotsCsvPath = null, bool $includeLlmIdentities = true): array
    {
        $llm = $this->llmPlan($includeLlmIdentities);
        $ahbotAccounts = $this->staffGuard()->accountsOutsideStaff($this->collectFromAhbotAccounts());
        $operatorPlayerbots = $playerbotsCsvPath === null
            ? []
            : $this->staffGuard()->accountsOutsideStaff($this->collectPlayerbotIdsFromFile($playerbotsCsvPath));

        return self::countsFor(
            $llm['add'],
            count($this->exclusions->excludedAccountIdsBySource(self::SOURCE_LLM_IDENTITIES)),
            count($llm['retire']),
            $this->staffRowsInLists(),
            $ahbotAccounts,
            $operatorPlayerbots,
        );
    }

    /**
     * Write every collected id to the exclusion lists. Staff rows
     * and LLM-seeded rows are retired first, so a re-run untags
     * anything a source wrongly tagged; an account still listed by
     * an account-level source is written back below. Repository
     * adds are idempotent, so a repeat run updates the source and
     * added_by columns instead of duplicating rows.
     *
     * @return array{llm_characters: int, removed_llm_accounts: int, removed_llm_characters: int, removed_staff_rows: int, ahbot_accounts: int, operator_playerbots: int}
     */
    public function apply(?string $playerbotsCsvPath, ?string $addedBy, bool $includeLlmIdentities = true): array
    {
        $addedBy = self::normaliseAddedBy($addedBy);

        $llm = $this->llmPlan($includeLlmIdentities);
        $ahbotAccounts = $this->staffGuard()->accountsOutsideStaff($this->collectFromAhbotAccounts());
        $operatorPlayerbots = $playerbotsCsvPath === null
            ? []
            : $this->staffGuard()->accountsOutsideStaff($this->collectPlayerbotIdsFromFile($playerbotsCsvPath));

        $removedStaffRows = $this->staffRowsInLists();
        foreach ($this->staffGuard()->staffAccountIds() as $accountId) {
            $this->exclusions->removeAccount($accountId);
        }
        foreach ($this->staffGuard()->staffCharacterGuids() as $guid) {
            $this->exclusions->removeCharacter($guid);
        }

        foreach ($llm['retire'] as $guid) {
            $this->exclusions->removeCharacter($guid);
        }
        foreach ($llm['add'] as $guid) {
            $this->exclusions->addCharacter($guid, self::SOURCE_LLM_IDENTITIES, $addedBy);
        }

        $removedLlmAccounts = 0;
        foreach ($this->exclusions->excludedAccountIdsBySource(self::SOURCE_LLM_IDENTITIES) as $accountId) {
            $this->exclusions->removeAccount($accountId);
            $removedLlmAccounts++;
        }

        foreach ($ahbotAccounts as $accountId) {
            $this->exclusions->addAccount($accountId, self::SOURCE_AHBOT_ACCOUNTS, $addedBy);
        }

        foreach ($operatorPlayerbots as $accountId) {
            $this->exclusions->addAccount($accountId, self::SOURCE_OPERATOR_PLAYERBOTS, $addedBy);
        }

        return self::countsFor(
            $llm['add'],
            $removedLlmAccounts,
            count($llm['retire']),
            $removedStaffRows,
            $ahbotAccounts,
            $operatorPlayerbots,
        );
    }

    /**
     * Staff account and character rows currently on the exclusion
     * lists, from any source.
     */
    private function staffRowsInLists(): int
    {
        $guard = $this->staffGuard();

        return count(array_intersect($guard->staffAccountIds(), $this->exclusions->excludedAccountIds()))
            + count(array_intersect($guard->staffCharacterGuids(), $this->exclusions->excludedCharacterGuids()));
    }

    /**
     * @param list<int> $llmCharacters
     * @param list<int> $ahbotAccounts
     * @param list<int> $operatorPlayerbots
     * @return array{llm_characters: int, removed_llm_accounts: int, removed_llm_characters: int, removed_staff_rows: int, ahbot_accounts: int, operator_playerbots: int}
     */
    private static function countsFor(
        array $llmCharacters,
        int $removedLlmAccounts,
        int $removedLlmCharacters,
        int $removedStaffRows,
        array $ahbotAccounts,
        array $operatorPlayerbots,
    ): array {
        return [
            'llm_characters' => count($llmCharacters),
            'removed_llm_accounts' => $removedLlmAccounts,
            'removed_llm_characters' => $removedLlmCharacters,
            'removed_staff_rows' => $removedStaffRows,
            'ahbot_accounts' => count($ahbotAccounts),
            'operator_playerbots' => count($operatorPlayerbots),
        ];
    }

    /**
     * Run one fixed-shape lookup and return its positive ids.
     *
     * The SQL and column name are fixed literals from this class,
     * never caller input, so nothing needs binding here. A
     * deployment without the named table or column raises a
     * PDOException, which the CLI reports as a scrubbed failure.
     * @return list<int>
     */
    private function selectPositiveInts(string $sql, string $column): array
    {
        $statement = $this->charactersPdo->prepare($sql);
        $statement->execute();

        $values = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                throw new UnexpectedValueException('Expected an associative row for bot bootstrap column ' . $column . '.');
            }

            $value = BotSourceIds::positiveIntOrNull($row[$column] ?? null);
            if ($value !== null) {
                $values[] = $value;
            }
        }

        return BotSourceIds::sortedUniquePositive($values);
    }

    private static function normaliseAddedBy(?string $addedBy): ?string
    {
        if ($addedBy === null) {
            return null;
        }

        $trimmed = trim($addedBy);
        if ($trimmed === '') {
            return null;
        }

        return mb_substr($trimmed, 0, self::ADDED_BY_MAX_LENGTH, 'UTF-8');
    }
}
