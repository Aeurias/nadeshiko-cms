<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\RateLimit;

use App\Database\ConnectionFactory;
use App\Database\PdoValueMapping;
use App\RateLimit\PdoRateLimiter;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Live round-trip proof for PdoRateLimiter against wow_cms.
 *
 * Skipped unless RUN_DB_INTEGRATION=1. Connects through
 * ConnectionFactory to the local wow_cms database, applies
 * database/002_rate_limits.sql, then creates and deletes its
 * own rate_limit_counters rows only.
 */
final class PdoRateLimiterIntegrationTest extends TestCase
{
    use PdoValueMapping;

    private ?PDO $cmsPdo = null;

    private ?PdoRateLimiter $limiter = null;

    private string $identifier = '';

    private string $otherIdentifier = '';

    public function testPdoRateLimiterRoundTrip(): void
    {
        if (getenv('RUN_DB_INTEGRATION') !== '1') {
            self::markTestSkipped('Set RUN_DB_INTEGRATION=1 to run the database integration test.');
        }

        $this->applyLocalTestDatabaseDefaults();

        $this->cmsPdo = ConnectionFactory::createCmsConnection();
        $this->applyRateLimitSchema($this->cmsPdo);
        $this->limiter = new PdoRateLimiter($this->cmsPdo);

        $suffix = bin2hex(random_bytes(8));
        $this->identifier = '198.51.100-' . $suffix;
        $this->otherIdentifier = '198.51.101-' . $suffix;

        try {
            $this->runRateLimitCycle($this->limiter);
        } finally {
            $this->cleanup();
        }
    }

    private function runRateLimitCycle(PdoRateLimiter $limiter): void
    {
        $initial = $limiter->check('login_ip', $this->identifier);
        self::assertTrue($initial->allowed);
        self::assertSame(0, $initial->attempts);
        self::assertSame(0, $initial->retryAfterSeconds);

        $first = $limiter->recordFailure('login_ip', $this->identifier);
        self::assertTrue($first->allowed);
        self::assertSame(1, $first->attempts);

        $second = $limiter->recordFailure('login_ip', $this->identifier);
        self::assertTrue($second->allowed);
        self::assertSame(2, $second->attempts);

        $third = $limiter->recordFailure('login_ip', $this->identifier);
        self::assertTrue($third->allowed);
        self::assertSame(3, $third->attempts);

        for ($attempt = 4; $attempt <= 10; $attempt++) {
            $decision = $limiter->recordFailure('login_ip', $this->identifier);
            self::assertSame($attempt, $decision->attempts);
            if ($attempt === 10) {
                self::assertFalse($decision->allowed);
                self::assertSame(2, $decision->retryAfterSeconds);
            }
        }

        $checked = $limiter->check('login_ip', $this->identifier);
        self::assertFalse($checked->allowed);
        self::assertSame(10, $checked->attempts);

        $otherIdentifier = $limiter->check('login_ip', $this->otherIdentifier);
        self::assertTrue($otherIdentifier->allowed);
        self::assertSame(0, $otherIdentifier->attempts);

        $otherScope = $limiter->check('login_account', $this->identifier);
        self::assertTrue($otherScope->allowed);
        self::assertSame(0, $otherScope->attempts);

        $accountFailure = $limiter->recordFailure('login_account', $this->identifier);
        self::assertSame(1, $accountFailure->attempts);
        self::assertSame(10, $limiter->check('login_ip', $this->identifier)->attempts);

        $this->assertOnlyTheIdentifierHashIsStored();

        $limiter->recordSuccess('login_account', $this->identifier);
        $afterSuccess = $limiter->check('login_account', $this->identifier);
        self::assertTrue($afterSuccess->allowed);
        self::assertSame(0, $afterSuccess->attempts);
        self::assertSame(10, $limiter->check('login_ip', $this->identifier)->attempts);

        $this->backdateWindow('login_ip', $this->identifier, 901);
        $afterExpiry = $limiter->check('login_ip', $this->identifier);
        self::assertTrue($afterExpiry->allowed);
        self::assertSame(0, $afterExpiry->attempts);

        // The upsert must restart an expired window at attempt 1,
        // not increment the stale counter to 4.
        $afterExpiryFailure = $limiter->recordFailure('login_ip', $this->identifier);
        self::assertTrue($afterExpiryFailure->allowed);
        self::assertSame(1, $afterExpiryFailure->attempts);
        self::assertSame(
            1,
            $this->countRowsFor('login_ip', $this->identifier),
            'The upsert must keep exactly one row per bucket.',
        );

        // Purge: a fresh bucket for the other identifier survives,
        // the backdated login_ip bucket is deleted.
        $limiter->recordFailure('login_ip', $this->otherIdentifier);
        $this->backdateWindow('login_ip', $this->identifier, 901);

        $purged = $limiter->purgeExpired(new DateTimeImmutable('now', new DateTimeZone('UTC')));
        self::assertGreaterThanOrEqual(1, $purged);
        self::assertSame(0, $this->countRowsFor('login_ip', $this->identifier));
        self::assertSame(1, $this->countRowsFor('login_ip', $this->otherIdentifier));

        // Purging again at (about) the same instant finds nothing left.
        self::assertSame(
            0,
            $limiter->purgeExpired(new DateTimeImmutable('now', new DateTimeZone('UTC'))),
        );
    }

    private function assertOnlyTheIdentifierHashIsStored(): void
    {
        $cmsPdo = $this->cmsPdo;
        self::assertNotNull($cmsPdo);

        $expectedHash = hash('sha256', 'login_ip:' . $this->identifier);
        $statement = $cmsPdo->prepare(
            'SELECT bucket_key, scope, key_hash FROM rate_limit_counters'
            . ' WHERE scope = ? AND key_hash = ?',
        );
        $statement->bindValue(1, 'login_ip', PDO::PARAM_STR);
        $statement->bindValue(2, $expectedHash, PDO::PARAM_STR);
        $statement->execute();

        $row = $statement->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        self::assertSame('login_ip:' . $expectedHash, self::rowString($row, 'bucket_key'));
        self::assertSame('login_ip', self::rowString($row, 'scope'));
        self::assertSame($expectedHash, self::rowString($row, 'key_hash'));
        self::assertStringNotContainsString(
            $this->identifier,
            self::rowString($row, 'bucket_key')
            . self::rowString($row, 'scope')
            . self::rowString($row, 'key_hash'),
        );
    }

    private function countRowsFor(string $scope, string $identifier): int
    {
        $cmsPdo = $this->cmsPdo;
        self::assertNotNull($cmsPdo);

        $statement = $cmsPdo->prepare(
            'SELECT COUNT(*) FROM rate_limit_counters WHERE scope = ? AND key_hash = ?',
        );
        $statement->bindValue(1, $scope, PDO::PARAM_STR);
        $statement->bindValue(2, hash('sha256', $scope . ':' . $identifier), PDO::PARAM_STR);
        $statement->execute();

        $count = $statement->fetchColumn();
        if (is_int($count)) {
            return $count;
        }

        if (is_string($count) && is_numeric($count)) {
            return (int) $count;
        }

        self::fail('Expected an integer row count from rate_limit_counters.');
    }

    private function backdateWindow(string $scope, string $identifier, int $seconds): void
    {
        $cmsPdo = $this->cmsPdo;
        self::assertNotNull($cmsPdo);

        $backdated = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->modify('-' . $seconds . ' seconds');
        $statement = $cmsPdo->prepare(
            'UPDATE rate_limit_counters SET window_start = ? WHERE bucket_key = ?',
        );
        $statement->bindValue(1, $backdated->format('Y-m-d H:i:s'), PDO::PARAM_STR);
        $statement->bindValue(
            2,
            $scope . ':' . hash('sha256', $scope . ':' . $identifier),
            PDO::PARAM_STR,
        );
        $statement->execute();
    }

    /**
     * Fill unset DB_CMS_* variables with the local test stack values.
     *
     * The app container sets the production-like database name
     * (nadeshiko_cms) that does not exist in the local MariaDB
     * container, so this test pins wow_cms by design. Host and
     * credentials only fill variables that are unset or empty,
     * so explicit CI values still win. The password is the
     * placeholder from docker/db/init/01-create-test-databases.sql.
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

    private function applyRateLimitSchema(PDO $cmsPdo): void
    {
        $schemaPath = dirname(__DIR__, 2) . '/database/002_rate_limits.sql';
        $schema = file_get_contents($schemaPath);
        if ($schema === false) {
            self::fail('Could not read the rate limit schema at ' . $schemaPath . '.');
        }

        $executed = $cmsPdo->exec($schema);
        self::assertNotFalse($executed, 'Applying database/002_rate_limits.sql failed.');
    }

    private function cleanup(): void
    {
        if ($this->cmsPdo === null) {
            return;
        }

        try {
            if ($this->limiter !== null) {
                foreach (['login_ip', 'login_account'] as $scope) {
                    $this->limiter->recordSuccess($scope, $this->identifier);
                    $this->limiter->recordSuccess($scope, $this->otherIdentifier);
                }
            }
        } catch (Throwable) {
            // The direct deletes below are the fallback cleanup path.
        }

        try {
            $statement = $this->cmsPdo->prepare(
                'DELETE FROM rate_limit_counters WHERE scope = ? AND key_hash = ?',
            );
            foreach (['login_ip', 'login_account'] as $scope) {
                foreach ([$this->identifier, $this->otherIdentifier] as $identifier) {
                    if ($identifier === '') {
                        continue;
                    }

                    $statement->bindValue(1, $scope, PDO::PARAM_STR);
                    $statement->bindValue(
                        2,
                        hash('sha256', $scope . ':' . $identifier),
                        PDO::PARAM_STR,
                    );
                    $statement->execute();
                }
            }
        } catch (Throwable) {
            // A failed cleanup must not mask the real test result.
        }
    }

    protected static function rowContext(): string
    {
        return 'rate limit column';
    }
}
