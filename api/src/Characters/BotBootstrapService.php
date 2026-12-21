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
 * Staff accounts (rows in acore_auth.account_access) are never
 * excluded, even when a bot identity table names their characters:
 * a mislabelled identity must not hide the operator from boards,
 * the armory or the online count. That check needs the auth
 * connection, so it only runs when one is injected.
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
     * Bot character guids and their owning accounts.
     *
     * The join uses characters.guid, the primary key, so the
     * database can resolve each bot character with a key lookup.
     *
     * @return array{characters: list<int>, accounts: list<int>}
     */
    public function collectFromLlmIdentities(): array
    {
        $characters = $this->selectPositiveInts(
            'SELECT bot_guid AS bot_guid FROM llm_bot_identities',
            'bot_guid',
        );
        $accounts = $this->selectPositiveInts(
            'SELECT DISTINCT c.account AS account'
            . ' FROM characters c'
            . ' JOIN llm_bot_identities l ON l.bot_guid = c.guid',
            'account',
        );

        return [
            'characters' => $characters,
            'accounts' => $accounts,
        ];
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
     * LLM identities with staff accounts and their characters removed.
     *
     * @return array{characters: list<int>, accounts: list<int>}
     */
    private function collectLlmExcludingStaff(): array
    {
        return (new StaffAccountGuard($this->charactersPdo, $this->authPdo))
            ->filter($this->collectFromLlmIdentities());
    }

    /**
     * Counts only, so a dry run reveals nothing about the ids.
     *
     * @return array{llm_characters: int, llm_accounts: int, ahbot_accounts: int, operator_playerbots: int}
     */
    public function preview(?string $playerbotsCsvPath = null): array
    {
        $llm = $this->collectLlmExcludingStaff();
        $ahbotAccounts = $this->collectFromAhbotAccounts();
        $operatorPlayerbots = $playerbotsCsvPath === null
            ? []
            : $this->collectPlayerbotIdsFromFile($playerbotsCsvPath);

        return self::countsFor($llm['characters'], $llm['accounts'], $ahbotAccounts, $operatorPlayerbots);
    }

    /**
     * Write every collected id to the exclusion lists.
     *
     * Repository adds are idempotent, so a repeat run updates the
     * source and added_by columns instead of duplicating rows.
     *
     * @return array{llm_characters: int, llm_accounts: int, ahbot_accounts: int, operator_playerbots: int}
     */
    public function apply(?string $playerbotsCsvPath, ?string $addedBy): array
    {
        $addedBy = self::normaliseAddedBy($addedBy);

        $llm = $this->collectLlmExcludingStaff();
        $ahbotAccounts = $this->collectFromAhbotAccounts();
        $operatorPlayerbots = $playerbotsCsvPath === null
            ? []
            : $this->collectPlayerbotIdsFromFile($playerbotsCsvPath);

        foreach ($llm['characters'] as $guid) {
            $this->exclusions->addCharacter($guid, self::SOURCE_LLM_IDENTITIES, $addedBy);
        }

        foreach ($llm['accounts'] as $accountId) {
            $this->exclusions->addAccount($accountId, self::SOURCE_LLM_IDENTITIES, $addedBy);
        }

        foreach ($ahbotAccounts as $accountId) {
            $this->exclusions->addAccount($accountId, self::SOURCE_AHBOT_ACCOUNTS, $addedBy);
        }

        foreach ($operatorPlayerbots as $accountId) {
            $this->exclusions->addAccount($accountId, self::SOURCE_OPERATOR_PLAYERBOTS, $addedBy);
        }

        return self::countsFor(
            $llm['characters'],
            $llm['accounts'],
            $ahbotAccounts,
            $operatorPlayerbots,
        );
    }

    /**
     * @param list<int> $llmCharacters
     * @param list<int> $llmAccounts
     * @param list<int> $ahbotAccounts
     * @param list<int> $operatorPlayerbots
     *
     * @return array{llm_characters: int, llm_accounts: int, ahbot_accounts: int, operator_playerbots: int}
     */
    private static function countsFor(
        array $llmCharacters,
        array $llmAccounts,
        array $ahbotAccounts,
        array $operatorPlayerbots,
    ): array {
        return [
            'llm_characters' => count($llmCharacters),
            'llm_accounts' => count($llmAccounts),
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
