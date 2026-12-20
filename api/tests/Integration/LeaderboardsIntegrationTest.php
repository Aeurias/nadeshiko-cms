<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Leaderboard\LeaderboardEntryRecord;
use App\Leaderboard\PdoLeaderboardRepository;
use App\Database\ConnectionFactory;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Live proof for leaderboard snapshots in wow_cms.
 *
 * Skipped unless RUN_DB_INTEGRATION=1. Connects through
 * ConnectionFactory to the local wow_cms database, applies
 * database/017_leaderboard_snapshots.sql twice (the second run
 * proves the IF NOT EXISTS guard), then replaces and lists its
 * own test boards only and deletes them afterwards. The
 * production board keys are never used here, so a local builder
 * run is left untouched.
 */
final class LeaderboardsIntegrationTest extends TestCase
{
    private const string BOARD_ALPHA = 'integration_alpha';

    private const string BOARD_BETA = 'integration_beta';

    public function testLeaderboardSnapshotsReplaceListAndCleanUp(): void
    {
        if (getenv('RUN_DB_INTEGRATION') !== '1') {
            self::markTestSkipped('Set RUN_DB_INTEGRATION=1 to run the leaderboards integration test.');
        }

        $this->applyLocalTestDatabaseDefaults();

        $cmsPdo = ConnectionFactory::createCmsConnection();
        $this->applyLeaderboardSchema($cmsPdo);
        $repository = new PdoLeaderboardRepository($cmsPdo);
        $builtAt = new DateTimeImmutable('2026-12-16 12:00:00', new DateTimeZone('UTC'));

        $base = random_int(1_800_000_000, 2_100_000_000);

        try {
            $this->cleanup($cmsPdo);

            self::assertSame([], $repository->listBoard(self::BOARD_ALPHA));

            $repository->replaceBoard(self::BOARD_ALPHA, [
                $this->entry(self::BOARD_ALPHA, $base, 'Alpha', 1000, '2026-01-01 00:00:00', null),
                $this->entry(self::BOARD_ALPHA, $base + 1, 'Bravo', 3000, '2026-02-01 00:00:00', 77),
                $this->entry(self::BOARD_ALPHA, $base + 2, 'Charlie', 3000, '2026-01-01 00:00:00', 77),
            ], $builtAt);
            $repository->replaceBoard(self::BOARD_BETA, [
                $this->entry(self::BOARD_BETA, $base, 'Alpha', 4000, '2026-01-01 00:00:00', null),
            ], $builtAt);

            $alpha = $repository->listBoard(self::BOARD_ALPHA);
            self::assertSame([$base + 2, $base + 1, $base], array_map(
                static fn (LeaderboardEntryRecord $record): int => $record->characterGuid,
                $alpha,
            ));
            self::assertSame('Charlie', $alpha[0]->characterName);
            self::assertSame(77, $alpha[0]->guildId);
            self::assertSame('2026-01-01 00:00:00', $alpha[0]->achievedAt);
            self::assertNull($alpha[2]->guildId);
            self::assertSame([$base + 2, $base + 1], array_map(
                static fn (LeaderboardEntryRecord $record): int => $record->characterGuid,
                $repository->listBoard(self::BOARD_ALPHA, 2),
            ));

            $repository->replaceBoard(self::BOARD_ALPHA, [
                $this->entry(self::BOARD_ALPHA, $base + 3, 'Delta', 500, null, null),
            ], $builtAt);
            self::assertSame([$base + 3], array_map(
                static fn (LeaderboardEntryRecord $record): int => $record->characterGuid,
                $repository->listBoard(self::BOARD_ALPHA),
            ));
            self::assertCount(1, $repository->listBoard(self::BOARD_BETA));
        } finally {
            $this->cleanup($cmsPdo);
        }
    }

    private function entry(
        string $boardKey,
        int $guid,
        string $name,
        int $score,
        ?string $achievedAt,
        ?int $guildId,
    ): LeaderboardEntryRecord {
        return new LeaderboardEntryRecord(
            boardKey: $boardKey,
            characterGuid: $guid,
            accountId: $guid,
            guildId: $guildId,
            characterName: $name,
            score: $score,
            achievedAt: $achievedAt,
        );
    }

    /**
     * Fill unset DB_CMS_* variables with the local test stack
     * values, mirroring BotExclusionsIntegrationTest. The
     * database name is pinned to wow_cms.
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

    private function applyLeaderboardSchema(PDO $cmsPdo): void
    {
        $schemaPath = dirname(__DIR__, 2) . '/database/017_leaderboard_snapshots.sql';
        $schema = file_get_contents($schemaPath);
        if ($schema === false) {
            self::fail('Could not read the leaderboard schema at ' . $schemaPath . '.');
        }

        foreach ([1, 2] as $attempt) {
            $executed = $cmsPdo->exec($schema);
            self::assertNotFalse($executed, 'Applying database/017_leaderboard_snapshots.sql failed.');
        }
    }

    private function cleanup(PDO $cmsPdo): void
    {
        try {
            $statement = $cmsPdo->prepare(
                'DELETE FROM leaderboard_snapshots WHERE board_key IN (?, ?)',
            );
            $statement->bindValue(1, self::BOARD_ALPHA, PDO::PARAM_STR);
            $statement->bindValue(2, self::BOARD_BETA, PDO::PARAM_STR);
            $statement->execute();
        } catch (Throwable) {
            // A failed cleanup must not mask the real test result.
        }
    }
}
