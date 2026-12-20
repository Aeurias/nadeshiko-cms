<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Characters;

/**
 * Bot exclusion enforcement for counts, search and boards.
 *
 * Enforcement is snapshot-at-build-time: each filter call fetches
 * the operator list once and applies that snapshot to the whole
 * input, so a list change mid-request never tears a single build.
 * Callers filter when they build a count, a search result or a
 * board, in PHP here in the CMS. There are no cross-database
 * joins: the wow_cms lists are never joined to acore_auth or
 * acore_characters, and no heuristic from the spike is applied at
 * query time.
 */
final class BotExclusionService
{
    public function __construct(
        private readonly BotExclusionRepositoryInterface $repository,
    ) {
    }

    /**
     * Snapshot of excluded account ids as a set map, fetched at
     * call time. Each call reads the repository list once through
     * array_flip and returns a frozen array<int, true> set; later
     * list changes never alter a set that has already been
     * returned. Callers that build one count or result should
     * fetch the set once and reuse that snapshot throughout.
     *
     * @return array<int, true>
     */
    public function excludedAccountIdSet(): array
    {
        $set = [];
        foreach (array_keys(array_flip($this->repository->excludedAccountIds())) as $accountId) {
            $set[$accountId] = true;
        }

        return $set;
    }

    /**
     * Snapshot of excluded character guids as a set map, fetched
     * at call time. Each call reads the repository list once
     * through array_flip and returns a frozen array<int, true>
     * set; later list changes never alter a set that has already
     * been returned. Callers that build one count or result
     * should fetch the set once and reuse that snapshot
     * throughout.
     *
     * @return array<int, true>
     */
    public function excludedCharacterGuidSet(): array
    {
        $set = [];
        foreach (array_keys(array_flip($this->repository->excludedCharacterGuids())) as $guid) {
            $set[$guid] = true;
        }

        return $set;
    }

    /**
     * Whether an account, or its character when one is given, is on
     * an operator bot exclusion list.
     */
    public function isExcluded(int $accountId, ?int $characterGuid = null): bool
    {
        if ($this->repository->isAccountExcluded($accountId)) {
            return true;
        }

        return $characterGuid !== null && $this->repository->isCharacterExcluded($characterGuid);
    }

    /**
     * Drop excluded account ids, preserving the input order and
     * values. The result is a reindexed list, built from one
     * snapshot fetch of the exclusion list.
     *
     * @param list<int> $ids
     *
     * @return list<int>
     */
    public function filterAccountIds(array $ids): array
    {
        $excluded = array_flip($this->repository->excludedAccountIds());

        $filtered = [];
        foreach ($ids as $id) {
            if (!array_key_exists($id, $excluded)) {
                $filtered[] = $id;
            }
        }

        return $filtered;
    }

    /**
     * Drop excluded character guids, preserving the input order
     * and values. The result is a reindexed list, built from one
     * snapshot fetch of the exclusion list.
     *
     * @param list<int> $guids
     *
     * @return list<int>
     */
    public function filterGuids(array $guids): array
    {
        $excluded = array_flip($this->repository->excludedCharacterGuids());

        $filtered = [];
        foreach ($guids as $guid) {
            if (!array_key_exists($guid, $excluded)) {
                $filtered[] = $guid;
            }
        }

        return $filtered;
    }
}
