<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Settings;

use App\Settings\PdoSiteSettingsRepository;
use App\Settings\SiteSettingRecord;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Transaction behaviour of the bulk settings write.
 *
 * The upsert SQL is MariaDB-only, so a real statement cannot run
 * on the SQLite in-memory databases the other PDO tests use.
 * These tests mock PDO to prove the statement and transaction
 * shape instead: one prepared statement, commit on success and
 * rollback on failure.
 */
final class PdoSiteSettingsRepositoryTest extends TestCase
{
    public function testSaveAllBindsEveryRowIntoOneStatementAndCommits(): void
    {
        $statement = $this->createMock(PDOStatement::class);
        $statement->expects(self::exactly(8))->method('bindValue')->willReturn(true);
        $statement->expects(self::once())->method('execute')->willReturn(true);

        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::once())->method('prepare')->willReturn($statement);
        $pdo->expects(self::once())->method('beginTransaction')->willReturn(true);
        $pdo->expects(self::once())->method('commit')->willReturn(true);
        $pdo->expects(self::never())->method('rollBack');

        $now = self::now();
        (new PdoSiteSettingsRepository($pdo))->saveAll([
            new SiteSettingRecord('site.name', false, 'Nadeshiko', $now),
            new SiteSettingRecord('smtp.password', true, 'enc:v1:stored', $now),
        ]);
    }

    public function testSaveAllRollsBackWhenTheStatementFails(): void
    {
        $statement = self::createStub(PDOStatement::class);
        $statement->method('bindValue')->willReturn(true);
        $statement->method('execute')->willThrowException(new RuntimeException('write failed'));

        $pdo = $this->createMock(PDO::class);
        $pdo->method('prepare')->willReturn($statement);
        $pdo->expects(self::once())->method('beginTransaction')->willReturn(true);
        $pdo->expects(self::never())->method('commit');
        $pdo->expects(self::once())->method('rollBack')->willReturn(true);
        $pdo->method('inTransaction')->willReturn(true);

        $this->expectException(RuntimeException::class);

        (new PdoSiteSettingsRepository($pdo))->saveAll([
            new SiteSettingRecord('site.name', false, 'Nadeshiko', self::now()),
        ]);
    }

    public function testSaveAllWithNoRecordsIssuesNothing(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::never())->method('prepare');
        $pdo->expects(self::never())->method('beginTransaction');

        (new PdoSiteSettingsRepository($pdo))->saveAll([]);
    }

    private static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-16 12:00:00', new DateTimeZone('UTC'));
    }
}
