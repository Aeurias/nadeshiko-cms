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
 * Operator bootstrap for the bot exclusion lists.
 *
 * This service copies operator-confirmed bot identities from the
 * characters database into the CMS exclusion lists. It reads the
 * LLM bot table and the AH bot account table, plus an optional
 * operator playerbot list file. It never applies a name, playtime
 * or count heuristic: only these explicit sources create entries.
 *
 * LLM identities are character-level only: they exclude the named
 * characters, never the owning account. One mislabelled character
 * must not hide every character on a real player's account, so
 * account rows previously seeded from that source are removed on
 * apply(). Account-level entries come only from the AH bot table
 * and the operator playerbot file.
 *
 * Staff accounts (rows in acore_auth.account_access) are never
 * excluded from any source, even when a bot identity table names
 * their characters: a mislabelled identity must not hide the
 * operator from boards, the armory or the online count. That
 * check needs the auth connection, so it only runs when one is
 * injected. Rows a source already seeded for a staff account are
 * removed on apply(), from every source, so promoting an account
 * to staff untags it on the next run.
 *
 * preview() collects the ids and returns counts only, so an
 * operator can check a run before writing anything. apply()
 * writes through the exclusion repository, whose idempotent adds
 * make a repeat run safe.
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
     *
     * The file holds one account id per line. Blank lines and
     * lines starting with '#' after trimming are skipped. Any
     * other line must be a positive integer: an invalid line
     * raises an exception that names its line number only, never
     * the line contents.
     *
     * @return list<int>
     */
    public function collectPlayerbotIdsFromFile(string $path): array
    {
        return PlayerbotFileReader::read($path);
    }

    /**
     * LLM identity characters with staff-owned characters removed.
     *
     * @return list<int>
     */
    private function collectLlmCharactersExcludingStaff(): array
    {
        return $this->staffGuard()->filter([
            'characters' => $this->collectFromLlmIdentities(),
            'accounts' => [],
        ])['characters'];
    }

    /**
     * Account ids with staff accounts removed.
     *
     * @param list<int> $accountIds
     *
     * @return list<int>
     */
    private function excludingStaffAccounts(array $accountIds): array
    {
        return $this->staffGuard()->filter([
            'characters' => [],
            'accounts' => $accountIds,
        ])['accounts'];
    }

    private function staffGuard(): StaffAccountGuard
    {
        return new StaffAccountGuard($this->charactersPdo, $this->authPdo);
    }

    /**
     * Counts only, so a dry run reveals nothing about the ids.
     * `removed_llm_accounts` is how many account rows seeded from
     * LLM identities an apply() would remove, and
     * `removed_staff_rows` the same for staff rows from any source.
     *
     * @return array{llm_characters: int, removed_llm_accounts: int, removed_staff_rows: int, ahbot_accounts: int, operator_playerbots: int}
     */
    public function preview(?string $playerbotsCsvPath = null): array
    {
        $llmCharacters = $this->collectLlmCharactersExcludingStaff();
        $ahbotAccounts = $this->excludingStaffAccounts($this->collectFromAhbotAccounts());
        $operatorPlayerbots = $playerbotsCsvPath === null
            ? []
            : $this->excludingStaffAccounts($this->collectPlayerbotIdsFromFile($playerbotsCsvPath));
        $removedLlmAccounts = count($this->exclusions->excludedAccountIdsBySource(self::SOURCE_LLM_IDENTITIES));
        $removedStaffRows = $this->staffRowsInLists();

        return self::countsFor($llmCharacters, $removedLlmAccounts, $removedStaffRows, $ahbotAccounts, $operatorPlayerbots);
    }

    /**
     * Write every collected id to the exclusion lists. Staff rows
     * are retired first, then account rows previously seeded from
     * LLM identities, so a re-run untags accounts either source
     * wrongly tagged; an account still listed by an account-level
     * source is written back below. Repository adds are idempotent,
     * so a repeat run updates the source and added_by columns
     * instead of duplicating rows.
     *
     * @return array{llm_characters: int, removed_llm_accounts: int, removed_staff_rows: int, ahbot_accounts: int, operator_playerbots: int}
     */
    public function apply(?string $playerbotsCsvPath, ?string $addedBy): array
    {
        $addedBy = self::normaliseAddedBy($addedBy);

        $llmCharacters = $this->collectLlmCharactersExcludingStaff();
        $ahbotAccounts = $this->excludingStaffAccounts($this->collectFromAhbotAccounts());
        $operatorPlayerbots = $playerbotsCsvPath === null
            ? []
            : $this->excludingStaffAccounts($this->collectPlayerbotIdsFromFile($playerbotsCsvPath));

        $removedStaffRows = $this->staffRowsInLists();
        foreach ($this->staffGuard()->staffAccountIds() as $accountId) {
            $this->exclusions->removeAccount($accountId);
        }
        foreach ($this->staffGuard()->staffCharacterGuids() as $guid) {
            $this->exclusions->removeCharacter($guid);
        }

        foreach ($llmCharacters as $guid) {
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

        return self::countsFor($llmCharacters, $removedLlmAccounts, $removedStaffRows, $ahbotAccounts, $operatorPlayerbots);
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
     *
     * @return array{llm_characters: int, removed_llm_accounts: int, removed_staff_rows: int, ahbot_accounts: int, operator_playerbots: int}
     */
    private static function countsFor(
        array $llmCharacters,
        int $removedLlmAccounts,
        int $removedStaffRows,
        array $ahbotAccounts,
        array $operatorPlayerbots,
    ): array {
        return [
            'llm_characters' => count($llmCharacters),
            'removed_llm_accounts' => $removedLlmAccounts,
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
     *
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
