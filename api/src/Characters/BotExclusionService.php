<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Characters;

use App\Settings\SiteSettingsService;

/**
 * Hides bots from counts, search and boards. Each call takes one
 * snapshot of the lists and uses it for the whole input, so a
 * list edit mid-request cannot split a result in half. Filtering
 * happens here in PHP. No cross-database joins. Per-surface
 * switches sit behind one master switch. No settings service
 * wired means every surface hides. Guild rosters are the one
 * exception by default, as noted on hidesBotsOn().
 */
final class BotExclusionService
{
    /**
     * The setting key that hides bots on each surface.
     *
     * @var array<string, string>
     */
    private const array SURFACE_SETTING_KEYS = [
        'online' => 'bots.hide_online',
        'map' => 'bots.hide_map',
        'leaderboards' => 'bots.hide_leaderboards',
        'guild' => 'bots.hide_guild',
        'armory' => 'bots.hide_armory',
        'profile' => 'bots.hide_profile',
    ];

    public function __construct(
        private readonly BotExclusionRepositoryInterface $repository,
        private readonly ?SiteSettingsService $settings = null,
    ) {
    }

    /**
     * Master AND surface switch must both be on. Unknown surface
     * follows master alone. Absent row = on everywhere EXCEPT
     * guild rosters, which list everyone by default: the bot lists
     * have wrongly tagged real players before, including a guild
     * leader, and hiding them from their own roster is where we
     * drew the line. No settings service = always on.
     */
    public function hidesBotsOn(string $surface): bool
    {
        if ($this->settings === null) {
            return true;
        }
        if (!$this->enabled()) {
            return false;
        }

        $key = self::SURFACE_SETTING_KEYS[$surface] ?? null;
        if ($key === null) {
            return true;
        }

        return $this->settings->getBool($key, $surface !== 'guild');
    }

    /**
     * The master Player bots switch. With no settings service the
     * feature counts as enabled, matching the hidesBotsOn()
     * defaults above.
     */
    public function enabled(): bool
    {
        return $this->settings === null || $this->settings->getBool('bots.enabled', true);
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

    /**
     * @return array<int, true>
     */
    public function excludedAccountIdSetFor(string $surface): array
    {
        return $this->hidesBotsOn($surface) ? $this->excludedAccountIdSet() : [];
    }

    /**
     * @return array<int, true>
     */
    public function excludedCharacterGuidSetFor(string $surface): array
    {
        return $this->hidesBotsOn($surface) ? $this->excludedCharacterGuidSet() : [];
    }

    public function isExcludedFor(string $surface, int $accountId, ?int $characterGuid = null): bool
    {
        return $this->hidesBotsOn($surface) && $this->isExcluded($accountId, $characterGuid);
    }

    /**
     * @param list<int> $ids
     *
     * @return list<int>
     */
    public function filterAccountIdsFor(string $surface, array $ids): array
    {
        return $this->hidesBotsOn($surface) ? $this->filterAccountIds($ids) : $ids;
    }

    /**
     * @param list<int> $guids
     *
     * @return list<int>
     */
    public function filterGuidsFor(string $surface, array $guids): array
    {
        return $this->hidesBotsOn($surface) ? $this->filterGuids($guids) : $guids;
    }
}
