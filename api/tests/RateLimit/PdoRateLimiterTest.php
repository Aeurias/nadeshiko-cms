<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\RateLimit;

use App\RateLimit\PdoRateLimiter;
use App\RateLimit\ProgressiveDelayPolicy;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Statement and transaction shape of the portable failure upsert.
 *
 * The upsert must stay valid on MariaDB 11.4 and MySQL 8.0, so no
 * RETURNING clause may reappear. These tests mock PDO to prove the
 * two-statement transaction: upsert, read the row back, then
 * commit; a missing row rolls back.
 */
final class PdoRateLimiterTest extends TestCase
{
    public function testRecordFailureUpsertsThenReadsTheRowBackAndCommits(): void
    {
        $upsert = $this->createMock(PDOStatement::class);
        $upsert->expects(self::exactly(9))->method('bindValue')->willReturn(true);
        $upsert->expects(self::once())->method('execute')->willReturn(true);

        $read = $this->createMock(PDOStatement::class);
        $read->expects(self::once())
            ->method('bindValue')
            ->with(1, 'login_ip:' . hash('sha256', 'login_ip:203.0.113.10'), PDO::PARAM_STR)
            ->willReturn(true);
        $read->expects(self::once())->method('execute')->willReturn(true);
        $read->expects(self::once())->method('fetch')->with(PDO::FETCH_ASSOC)->willReturn([
            'attempts' => 2,
            'window_start' => '2026-12-16 11:59:00',
        ]);

        $sql = [];

        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::once())->method('beginTransaction')->willReturn(true);
        $pdo->expects(self::once())->method('commit')->willReturn(true);
        $pdo->expects(self::never())->method('rollBack');
        $pdo->expects(self::exactly(2))->method('prepare')->willReturnCallback(
            function (string $statement) use (&$sql, $upsert, $read): PDOStatement {
                $sql[] = $statement;

                return count($sql) === 1 ? $upsert : $read;
            },
        );

        $decision = (new PdoRateLimiter($pdo, self::fixedPolicy()))
            ->recordFailure('login_ip', '203.0.113.10');

        self::assertTrue($decision->allowed);
        self::assertSame(2, $decision->attempts);
        self::assertStringNotContainsString('RETURNING', $sql[0]);
        self::assertStringContainsString('ON DUPLICATE KEY UPDATE', $sql[0]);
        self::assertStringContainsString('SELECT attempts, window_start', $sql[1]);
    }

    public function testRecordFailureRollsBackWhenTheRowCannotBeRead(): void
    {
        $upsert = self::createStub(PDOStatement::class);
        $upsert->method('bindValue')->willReturn(true);
        $upsert->method('execute')->willReturn(true);

        $read = self::createStub(PDOStatement::class);
        $read->method('bindValue')->willReturn(true);
        $read->method('execute')->willReturn(true);
        $read->method('fetch')->willReturn(false);

        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::once())->method('beginTransaction')->willReturn(true);
        $pdo->expects(self::never())->method('commit');
        $pdo->expects(self::once())->method('rollBack')->willReturn(true);
        $pdo->method('inTransaction')->willReturn(true);
        $pdo->method('prepare')->willReturnOnConsecutiveCalls($upsert, $read);

        $this->expectException(RuntimeException::class);

        (new PdoRateLimiter($pdo, self::fixedPolicy()))
            ->recordFailure('login_ip', '203.0.113.10');
    }

    private static function fixedPolicy(): ProgressiveDelayPolicy
    {
        return new ProgressiveDelayPolicy(
            static fn (): DateTimeImmutable => new DateTimeImmutable(
                '2026-12-16 12:00:00',
                new DateTimeZone('UTC'),
            ),
        );
    }
}
