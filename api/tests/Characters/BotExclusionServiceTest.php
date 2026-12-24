<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Characters;

use App\Characters\BotExclusionRepositoryInterface;
use App\Characters\BotExclusionService;
use App\Settings\SettingsEncryption;
use App\Settings\SiteSettingsService;
use App\Tests\App\Support\AdminSettingsFakeSettingsRepository;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class BotExclusionServiceTest extends TestCase
{
    public function testExcludedAccountIdSetIsATrueSetFromRepositoryList(): void
    {
        $service = new BotExclusionService(new FakeBotExclusionRepository(
            excludedAccountIds: [30, 10],
            excludedCharacterGuids: [202, 101],
        ));

        self::assertSame([30 => true, 10 => true], $service->excludedAccountIdSet());
        self::assertSame([202 => true, 101 => true], $service->excludedCharacterGuidSet());
    }

    public function testExcludedSetsAreEmptyWhenListsAreEmpty(): void
    {
        $service = new BotExclusionService(new FakeBotExclusionRepository());

        self::assertSame([], $service->excludedAccountIdSet());
        self::assertSame([], $service->excludedCharacterGuidSet());
    }

    public function testExcludedSetsCollapseDuplicateIdsIntoOneKey(): void
    {
        $service = new BotExclusionService(new FakeBotExclusionRepository(
            excludedAccountIds: [10, 10, 20],
            excludedCharacterGuids: [101, 101],
        ));

        self::assertSame([10 => true, 20 => true], $service->excludedAccountIdSet());
        self::assertSame([101 => true], $service->excludedCharacterGuidSet());
    }

    public function testExcludedSetsAreSnapshotsFrozenAtCallTime(): void
    {
        $repository = new FakeBotExclusionRepository(
            excludedAccountIds: [10],
            excludedCharacterGuids: [101],
        );
        $service = new BotExclusionService($repository);

        $accountSet = $service->excludedAccountIdSet();
        $guidSet = $service->excludedCharacterGuidSet();

        $repository->addAccount(20, 'test-seed');
        $repository->addCharacter(202, 'test-seed');

        self::assertSame([10 => true], $accountSet);
        self::assertSame([101 => true], $guidSet);
        self::assertSame([10 => true, 20 => true], $service->excludedAccountIdSet());
        self::assertSame([101 => true, 202 => true], $service->excludedCharacterGuidSet());
    }

    public function testExcludedSetsFetchEachRepositoryListOncePerCall(): void
    {
        $repository = new FakeBotExclusionRepository(
            excludedAccountIds: [10],
            excludedCharacterGuids: [101],
        );
        $service = new BotExclusionService($repository);

        $service->excludedAccountIdSet();
        $service->excludedCharacterGuidSet();

        self::assertSame(1, $repository->excludedAccountIdsCalls);
        self::assertSame(1, $repository->excludedCharacterGuidsCalls);

        $service->excludedAccountIdSet();
        $service->excludedCharacterGuidSet();

        self::assertSame(2, $repository->excludedAccountIdsCalls);
        self::assertSame(2, $repository->excludedCharacterGuidsCalls);
    }

    public function testIsExcludedMatchesAccountGuidAndKeptPairs(): void
    {
        $service = new BotExclusionService(new FakeBotExclusionRepository(
            excludedAccountIds: [10],
            excludedCharacterGuids: [101],
        ));

        self::assertTrue($service->isExcluded(10));
        self::assertTrue($service->isExcluded(10, 999));
        self::assertTrue($service->isExcluded(20, 101));
        self::assertTrue($service->isExcluded(10, 101));
        self::assertFalse($service->isExcluded(20));
        self::assertFalse($service->isExcluded(20, 999));
    }

    public function testIsExcludedIsFalseForEverythingWhenListsAreEmpty(): void
    {
        $service = new BotExclusionService(new FakeBotExclusionRepository());

        self::assertFalse($service->isExcluded(10));
        self::assertFalse($service->isExcluded(10, 101));
    }

    public function testFilterAccountIdsDropsExcludedAndPreservesOrder(): void
    {
        $service = new BotExclusionService(new FakeBotExclusionRepository(
            excludedAccountIds: [10, 30],
        ));

        self::assertSame(
            [40, 20, 50],
            $service->filterAccountIds([40, 10, 20, 30, 50]),
        );
        self::assertSame([], $service->filterAccountIds([10, 30]));
        self::assertSame([], $service->filterAccountIds([]));
    }

    public function testFilterAccountIdsKeepsEverythingWhenListIsEmpty(): void
    {
        $service = new BotExclusionService(new FakeBotExclusionRepository());

        self::assertSame([30, 10, 20], $service->filterAccountIds([30, 10, 20]));
    }

    public function testFilterGuidsDropsExcludedAndPreservesOrder(): void
    {
        $service = new BotExclusionService(new FakeBotExclusionRepository(
            excludedCharacterGuids: [101, 303],
        ));

        self::assertSame(
            [404, 202, 505],
            $service->filterGuids([404, 101, 202, 303, 505]),
        );
        self::assertSame([], $service->filterGuids([101, 303]));
        self::assertSame([], $service->filterGuids([]));
    }

    public function testFilterGuidsKeepsEverythingWhenListIsEmpty(): void
    {
        $service = new BotExclusionService(new FakeBotExclusionRepository());

        self::assertSame([303, 101, 202], $service->filterGuids([303, 101, 202]));
    }

    public function testEverySurfaceExceptGuildHidesBotsByDefaultWhenNoSettingIsStored(): void
    {
        $service = $this->service([]);

        foreach (['online', 'map', 'leaderboards', 'armory', 'profile'] as $surface) {
            self::assertTrue($service->hidesBotsOn($surface), $surface);
        }
        self::assertFalse($service->hidesBotsOn('guild'), 'guild rosters list everyone by default');
        self::assertTrue($service->isExcludedFor('map', 10, 101));
        self::assertFalse($service->isExcludedFor('guild', 10, 101));
        self::assertSame([10 => true], $service->excludedAccountIdSetFor('online'));
        self::assertSame([], $service->excludedAccountIdSetFor('guild'));
    }

    public function testTheMasterSwitchShowsBotsEverywhere(): void
    {
        $service = $this->service(['bots.enabled' => '0']);

        foreach (['online', 'map', 'leaderboards', 'guild', 'armory', 'profile'] as $surface) {
            self::assertFalse($service->hidesBotsOn($surface), $surface);
            self::assertSame([], $service->excludedAccountIdSetFor($surface), $surface);
            self::assertSame([], $service->excludedCharacterGuidSetFor($surface), $surface);
        }
        self::assertFalse($service->isExcludedFor('armory', 10, 101));
        self::assertSame([101, 202], $service->filterGuidsFor('map', [101, 202]));
        self::assertSame([10, 20], $service->filterAccountIdsFor('online', [10, 20]));
    }

    public function testASurfaceSwitchShowsBotsOnlyOnThatSurface(): void
    {
        $service = $this->service(['bots.hide_map' => '0']);

        self::assertFalse($service->hidesBotsOn('map'));
        self::assertTrue($service->hidesBotsOn('online'));
        self::assertFalse($service->isExcludedFor('map', 10, 101));
        self::assertTrue($service->isExcludedFor('online', 10, 101));
        self::assertSame([101], $service->filterGuidsFor('map', [101]));
        self::assertSame([], $service->filterGuidsFor('leaderboards', [101]));
    }

    public function testEnabledReflectsTheMasterSwitch(): void
    {
        self::assertTrue($this->service([])->enabled());
        self::assertTrue($this->service(['bots.enabled' => '1'])->enabled());
        self::assertFalse($this->service(['bots.enabled' => '0'])->enabled());
        self::assertTrue((new BotExclusionService(new FakeBotExclusionRepository()))->enabled());
    }

    /**
     * @param array<string, string> $values
     */
    private function service(array $values): BotExclusionService
    {
        $repository = new AdminSettingsFakeSettingsRepository();
        foreach ($values as $key => $value) {
            $repository->put($key, $value, false, new DateTimeImmutable('2026-12-03 12:00:00'));
        }

        return new BotExclusionService(
            new FakeBotExclusionRepository(excludedAccountIds: [10], excludedCharacterGuids: [101]),
            new SiteSettingsService(
                $repository,
                new SettingsEncryption(static fn (): string => 'bot-settings-test-key-0123456789abcdef'),
            ),
        );
    }
}

/**
 * In-memory bot exclusion lists with fixed contents, so service
 * tests can assert exact sets and filters without a database.
 * add and remove mutate the lists, which lets snapshot tests
 * prove a previously returned set stays frozen.
 */
final class FakeBotExclusionRepository implements BotExclusionRepositoryInterface
{
    /**
     * @var list<int>
     */
    public array $excludedAccountIdList;

    /**
     * @var list<int>
     */
    public array $excludedCharacterGuidList;

    public int $excludedAccountIdsCalls = 0;

    public int $excludedCharacterGuidsCalls = 0;

    /**
     * @param list<int> $excludedAccountIds
     * @param list<int> $excludedCharacterGuids
     */
    public function __construct(array $excludedAccountIds = [], array $excludedCharacterGuids = [])
    {
        $this->excludedAccountIdList = $excludedAccountIds;
        $this->excludedCharacterGuidList = $excludedCharacterGuids;
    }

    public function addAccount(int $accountId, string $source, ?string $addedBy = null): void
    {
        if (!in_array($accountId, $this->excludedAccountIdList, true)) {
            $this->excludedAccountIdList[] = $accountId;
        }
    }

    public function removeAccount(int $accountId): void
    {
        $this->excludedAccountIdList = self::withoutId($this->excludedAccountIdList, $accountId);
    }

    public function isAccountExcluded(int $accountId): bool
    {
        return in_array($accountId, $this->excludedAccountIdList, true);
    }

    public function excludedAccountIds(): array
    {
        $this->excludedAccountIdsCalls++;

        return $this->excludedAccountIdList;
    }

    /**
     * @return list<int>
     */
    public function excludedAccountIdsBySource(string $source): array
    {
        return [];
    }

    public function addCharacter(int $guid, string $source, ?string $addedBy = null): void
    {
        if (!in_array($guid, $this->excludedCharacterGuidList, true)) {
            $this->excludedCharacterGuidList[] = $guid;
        }
    }

    public function removeCharacter(int $guid): void
    {
        $this->excludedCharacterGuidList = self::withoutId($this->excludedCharacterGuidList, $guid);
    }

    public function isCharacterExcluded(int $guid): bool
    {
        return in_array($guid, $this->excludedCharacterGuidList, true);
    }

    public function excludedCharacterGuids(): array
    {
        $this->excludedCharacterGuidsCalls++;

        return $this->excludedCharacterGuidList;
    }

    public function excludedCharacterGuidsBySource(string $source): array
    {
        return [];
    }

    /**
     * @param list<int> $ids
     *
     * @return list<int>
     */
    private static function withoutId(array $ids, int $removedId): array
    {
        $kept = [];
        foreach ($ids as $id) {
            if ($id !== $removedId) {
                $kept[] = $id;
            }
        }

        return $kept;
    }
}
