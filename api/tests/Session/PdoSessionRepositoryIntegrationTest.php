<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Session;

use App\Database\ConnectionFactory;
use App\Session\PdoSessionRepository;
use App\Session\SessionRecord;
use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Live proof for the PDO session repository against MariaDB.
 *
 * Skipped unless RUN_DB_INTEGRATION=1. The sessions table is a
 * connection-scoped temporary table, so the test never touches a
 * real session row.
 */
final class PdoSessionRepositoryIntegrationTest extends TestCase
{
    private ?PDO $cmsPdo = null;

    private ?PdoSessionRepository $repository = null;

    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        if (getenv('RUN_DB_INTEGRATION') !== '1') {
            self::markTestSkipped('Set RUN_DB_INTEGRATION=1 to run the database integration test.');
        }

        $this->applyLocalTestDatabaseDefaults();
        $this->cmsPdo = ConnectionFactory::createCmsConnection();
        $this->cmsPdo->exec(
            'CREATE TEMPORARY TABLE sessions ('
            . ' token_hash VARCHAR(64) NOT NULL PRIMARY KEY,'
            . ' account_id INT NOT NULL,'
            . ' auth_method VARCHAR(32) NOT NULL,'
            . ' csrf_hash VARCHAR(64) NULL,'
            . ' created_at DATETIME NOT NULL,'
            . ' last_seen_at DATETIME NOT NULL,'
            . ' idle_expires_at DATETIME NOT NULL,'
            . ' absolute_expires_at DATETIME NOT NULL,'
            . ' step_up_at DATETIME NULL,'
            . ' ip_address VARCHAR(45) NULL,'
            . ' user_agent VARCHAR(255) NULL,'
            . ' claim_restricted TINYINT NOT NULL DEFAULT 1'
            . ') ENGINE=InnoDB',
        );
        $this->repository = new PdoSessionRepository($this->cmsPdo);
        $this->now = new DateTimeImmutable('2026-12-16T12:00:00+00:00');
    }

    protected function tearDown(): void
    {
        $this->cmsPdo?->exec('DROP TEMPORARY TABLE IF EXISTS sessions');
        $this->cmsPdo = null;
        $this->repository = null;
    }

    public function testTouchTwiceInTheSameSecondKeepsTheSessionValid(): void
    {
        $repository = $this->repository();
        $record = $this->record(str_repeat('a', 64));
        $repository->create($record);

        $touchAt = $this->now->modify('+60 seconds');
        $idleExpiresAt = $touchAt->modify('+1800 seconds');

        self::assertTrue($repository->touchSession($record->tokenHash, $idleExpiresAt, $touchAt));
        self::assertTrue($repository->touchSession($record->tokenHash, $idleExpiresAt, $touchAt));
    }

    public function testTouchRejectsDeletedAndExpiredSessions(): void
    {
        $repository = $this->repository();
        $touchAt = $this->now->modify('+60 seconds');

        $deleted = $this->record(str_repeat('b', 64));
        $repository->create($deleted);
        $repository->deleteByTokenHash($deleted->tokenHash);
        self::assertFalse(
            $repository->touchSession($deleted->tokenHash, $touchAt->modify('+1800 seconds'), $touchAt),
        );

        $expired = $this->record(
            str_repeat('c', 64),
            idleExpiresAt: $touchAt,
            absoluteExpiresAt: $this->now->modify('+7200 seconds'),
        );
        $repository->create($expired);
        self::assertFalse(
            $repository->touchSession($expired->tokenHash, $touchAt->modify('+1800 seconds'), $touchAt),
        );
    }

    private function repository(): PdoSessionRepository
    {
        $repository = $this->repository;
        self::assertNotNull($repository);

        return $repository;
    }

    private function record(
        string $tokenHash,
        ?DateTimeImmutable $idleExpiresAt = null,
        ?DateTimeImmutable $absoluteExpiresAt = null,
    ): SessionRecord {
        return new SessionRecord(
            tokenHash: $tokenHash,
            accountId: 42,
            authMethod: 'password',
            csrfTokenHash: null,
            createdAt: $this->now,
            lastActivityAt: $this->now,
            idleExpiresAt: $idleExpiresAt ?? $this->now->modify('+1800 seconds'),
            absoluteExpiresAt: $absoluteExpiresAt ?? $this->now->modify('+7200 seconds'),
        );
    }

    /**
     * Fill unset DB_CMS_* variables with the local test stack values.
     */
    private function applyLocalTestDatabaseDefaults(): void
    {
        $defaults = [
            'DB_CMS_HOST' => 'db',
            'DB_CMS_PORT' => '3306',
            'DB_CMS_NAME' => 'wow_cms',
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
    }
}
