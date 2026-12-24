<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Characters;

/**
 * Operator-maintained bot exclusion lists in wow_cms.
 *
 * Implementations must use prepared statements. The lists are
 * populated by operators (characters seeded from
 * llm_bot_identities; accounts from _ahbot_accts and the
 * operator-confirmed playerbot account list); heuristic signals
 * from the spike must never be encoded as runtime rules in this
 * interface. Enforcement reads these lists only.
 */
interface BotExclusionRepositoryInterface
{
    /**
     * Add one account to the bot exclusion list, or update its
     * source and added_by when it is already listed, so re-seeding
     * is idempotent.
     */
    public function addAccount(int $accountId, string $source, ?string $addedBy = null): void;

    /**
     * Remove one account from the bot exclusion list. Removing an
     * account that is not listed is a no-op.
     */
    public function removeAccount(int $accountId): void;

    /**
     * Whether one account is on the bot exclusion list.
     */
    public function isAccountExcluded(int $accountId): bool;

    /**
     * Every excluded account id, ordered by account id.
     * Implementations guard the result with a hard row cap.
     *
     * @return list<int>
     */
    public function excludedAccountIds(): array;

    /**
     * Excluded account ids that were seeded from one source,
     * ordered by account id, with the same hard row cap as the
     * other list methods. Used to retire rows a source no longer
     * contributes.
     *
     * @return list<int>
     */
    public function excludedAccountIdsBySource(string $source): array;

    /**
     * Add one character to the bot exclusion list, or update its
     * source and added_by when it is already listed, so re-seeding
     * is idempotent.
     */
    public function addCharacter(int $guid, string $source, ?string $addedBy = null): void;

    /**
     * Remove one character from the bot exclusion list. Removing a
     * character that is not listed is a no-op.
     */
    public function removeCharacter(int $guid): void;

    /**
     * Whether one character is on the bot exclusion list.
     */
    public function isCharacterExcluded(int $guid): bool;

    /**
     * Every excluded character guid, ordered by guid. Implementations
     * guard the result with a hard row cap.
     *
     * @return list<int>
     */
    public function excludedCharacterGuids(): array;

    /**
     * Excluded character guids that were seeded from one source,
     * ordered by guid, with the same hard row cap as the other list
     * methods. Used to retire rows a source no longer contributes.
     *
     * @return list<int>
     */
    public function excludedCharacterGuidsBySource(string $source): array;
}
