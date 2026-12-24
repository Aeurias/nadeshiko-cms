<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Characters\BotExclusionService;
use App\Characters\PdoBotExclusionRepository;
use App\Database\ConnectionFactory;
use PDO;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Live proof for the bot exclusion lists in wow_cms.
 *
 * Skipped unless RUN_DB_INTEGRATION=1. Connects through
 * ConnectionFactory to the local wow_cms database, applies
 * database/006_bot_exclusions.sql twice (the second run proves
 * the IF NOT EXISTS guards), then adds and removes its own fake
 * high account and character ids only. There is no foreign key to
 * the game databases, so no game rows are needed.
 *
 * List assertions use counts and membership, not exact list
 * equality: the wow_cms lists may already hold operator rows.
 */
final class BotExclusionsIntegrationTest extends TestCase
{
    public function testBotExclusionListsAddFilterAndRemove(): void
    {
        if (getenv('RUN_DB_INTEGRATION') !== '1') {
            self::markTestSkipped('Set RUN_DB_INTEGRATION=1 to run the bot exclusions integration test.');
        }

        $this->applyLocalTestDatabaseDefaults();

        $cmsPdo = ConnectionFactory::createCmsConnection();
        $this->applyBotExclusionsSchema($cmsPdo);

        $repository = new PdoBotExclusionRepository($cmsPdo);
        $service = new BotExclusionService($repository);

        $base = random_int(1_800_000_000, 2_100_000_000);
        $excludedAccountId = $base;
        $keptAccountId = $base + 1;
        $secondExcludedAccountId = $base + 2;
        $secondKeptAccountId = $base + 3;
        $excludedGuid = $base + 4;
        $keptGuid = $base + 5;
        $secondExcludedGuid = $base + 6;
        $secondKeptGuid = $base + 7;

        $accountIds = [
            $excludedAccountId,
            $keptAccountId,
            $secondExcludedAccountId,
            $secondKeptAccountId,
        ];
        $guids = [
            $excludedGuid,
            $keptGuid,
            $secondExcludedGuid,
            $secondKeptGuid,
        ];

        try {
            $this->cleanup($cmsPdo, $accountIds, $guids);

            self::assertFalse($repository->isAccountExcluded($excludedAccountId));
            self::assertFalse($repository->isCharacterExcluded($excludedGuid));
            self::assertFalse($service->isExcluded($keptAccountId, $keptGuid));

            $accountsBefore = count($repository->excludedAccountIds());
            $charactersBefore = count($repository->excludedCharacterGuids());

            $repository->addAccount($excludedAccountId, 'integration-test-seed', 'integration-test');
            $repository->addAccount($secondExcludedAccountId, 'integration-test-seed', 'integration-test');
            $repository->addCharacter($excludedGuid, 'integration-test-seed', 'integration-test');
            $repository->addCharacter($secondExcludedGuid, 'integration-test-seed', 'integration-test');

            self::assertTrue($repository->isAccountExcluded($excludedAccountId));
            self::assertTrue($repository->isAccountExcluded($secondExcludedAccountId));
            self::assertFalse($repository->isAccountExcluded($keptAccountId));
            self::assertTrue($repository->isCharacterExcluded($excludedGuid));
            self::assertTrue($repository->isCharacterExcluded($secondExcludedGuid));
            self::assertFalse($repository->isCharacterExcluded($keptGuid));

            self::assertTrue($service->isExcluded($excludedAccountId));
            self::assertTrue($service->isExcluded($keptAccountId, $excludedGuid));
            self::assertTrue($service->isExcluded($excludedAccountId, $keptGuid));
            self::assertFalse($service->isExcluded($keptAccountId, $keptGuid));

            self::assertCount($accountsBefore + 2, $repository->excludedAccountIds());
            self::assertContains($excludedAccountId, $repository->excludedAccountIds());
            self::assertContains($secondExcludedAccountId, $repository->excludedAccountIds());
            self::assertCount($charactersBefore + 2, $repository->excludedCharacterGuids());
            self::assertContains($excludedGuid, $repository->excludedCharacterGuids());
            self::assertContains($secondExcludedGuid, $repository->excludedCharacterGuids());

            $repository->addAccount(
                $excludedAccountId,
                'integration-test-reseed',
                'integration-test-again',
            );
            $repository->addCharacter($excludedGuid, 'integration-test-reseed', 'integration-test-again');

            self::assertTrue($repository->isAccountExcluded($excludedAccountId));
            self::assertTrue($repository->isCharacterExcluded($excludedGuid));
            self::assertCount($accountsBefore + 2, $repository->excludedAccountIds());
            self::assertCount($charactersBefore + 2, $repository->excludedCharacterGuids());
            $this->assertAccountSource($cmsPdo, $excludedAccountId);

            self::assertContains(
                $excludedAccountId,
                $repository->excludedAccountIdsBySource('integration-test-reseed'),
            );
            self::assertNotContains(
                $excludedAccountId,
                $repository->excludedAccountIdsBySource('integration-test-seed'),
            );
            self::assertContains(
                $excludedGuid,
                $repository->excludedCharacterGuidsBySource('integration-test-reseed'),
            );
            self::assertNotContains(
                $excludedGuid,
                $repository->excludedCharacterGuidsBySource('integration-test-seed'),
            );

            self::assertSame(
                [$secondKeptAccountId, $keptAccountId],
                $service->filterAccountIds([
                    $secondKeptAccountId,
                    $excludedAccountId,
                    $keptAccountId,
                    $secondExcludedAccountId,
                ]),
                'Filtering accounts must preserve the input order.',
            );
            self::assertSame(
                [$keptGuid, $secondKeptGuid],
                $service->filterGuids([
                    $secondExcludedGuid,
                    $keptGuid,
                    $excludedGuid,
                    $secondKeptGuid,
                ]),
                'Filtering guids must preserve the input order.',
            );

            $repository->removeAccount($excludedAccountId);
            self::assertFalse($repository->isAccountExcluded($excludedAccountId));
            self::assertFalse($service->isExcluded($excludedAccountId, $keptGuid));
            self::assertCount($accountsBefore + 1, $repository->excludedAccountIds());

            $repository->removeCharacter($excludedGuid);
            self::assertFalse($repository->isCharacterExcluded($excludedGuid));
            self::assertFalse($service->isExcluded($keptAccountId, $excludedGuid));
            self::assertCount($charactersBefore + 1, $repository->excludedCharacterGuids());
        } finally {
            $this->cleanup($cmsPdo, $accountIds, $guids);
        }
    }

    /**
     * Fill unset DB_CMS_* variables with the local test stack values,
     * mirroring PdoTokenRepositoryIntegrationTest. Host and credentials
     * only fill variables that are unset or empty, so explicit CI
     * values still win. The database name is pinned to wow_cms.
     */
    private function applyLocalTestDatabaseDefaults(): void
    {
        $defaults = [
            'DB_CMS_HOST' => 'db',
            'DB_CMS_PORT' => '3306',
            'DB_CMS_USER' => 'wow_cms_dev',
            'DB_CMS_PASS' => 'dev-only-change-me',
        ];

        foreach ($defaults as $name => $value) {
            $current = getenv($name);
            if ($current === false || $current === '') {
                putenv($name . '=' . $value);
                $_ENV[$name] = $value;
                $_SERVER[$name] = $value;
            }
        }

        putenv('DB_CMS_NAME=wow_cms');
        $_ENV['DB_CMS_NAME'] = 'wow_cms';
        $_SERVER['DB_CMS_NAME'] = 'wow_cms';
    }

    private function applyBotExclusionsSchema(PDO $cmsPdo): void
    {
        $schemaPath = dirname(__DIR__, 2) . '/database/006_bot_exclusions.sql';
        $schema = file_get_contents($schemaPath);
        if ($schema === false) {
            self::fail('Could not read the bot exclusions schema at ' . $schemaPath . '.');
        }

        // 006 runs twice on purpose: the second run must be a
        // no-op, proving its IF NOT EXISTS guards are idempotent.
        foreach ([1, 2] as $attempt) {
            $executed = $cmsPdo->exec($schema);
            self::assertNotFalse($executed, 'Applying database/006_bot_exclusions.sql failed.');
        }
    }

    private function assertAccountSource(PDO $cmsPdo, int $accountId): void
    {
        $statement = $cmsPdo->prepare(
            'SELECT source, added_by FROM bot_excluded_accounts WHERE account_id = ?',
        );
        $statement->bindValue(1, $accountId, PDO::PARAM_INT);
        $statement->execute();

        $row = $statement->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        self::assertSame('integration-test-reseed', $row['source'] ?? null);
        self::assertSame('integration-test-again', $row['added_by'] ?? null);
    }

    /**
     * @param list<int> $accountIds
     * @param list<int> $guids
     */
    private function cleanup(PDO $cmsPdo, array $accountIds, array $guids): void
    {
        $repository = new PdoBotExclusionRepository($cmsPdo);

        foreach ($accountIds as $accountId) {
            try {
                $repository->removeAccount($accountId);
            } catch (Throwable) {
                // A failed cleanup must not mask the real test result.
            }
        }

        foreach ($guids as $guid) {
            try {
                $repository->removeCharacter($guid);
            } catch (Throwable) {
                // A failed cleanup must not mask the real test result.
            }
        }
    }
}
