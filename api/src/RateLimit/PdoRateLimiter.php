<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\RateLimit;

use App\Database\PdoValueMapping;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * One row per bucket hash. No scans, no N+1.
 *
 * Hashing is not anonymising. Account ids are easy to guess, so
 * these rows are personal data. Erasure deletes account-linked
 * buckets; IP-only buckets stay until they expire.
 *
 * recordFailure() upserts and reads back in one transaction because
 * MariaDB's RETURNING does not exist on MySQL 8. Keep the attempts
 * assignment before window_start in that SQL: both IFs must see the
 * stored window start, or expired windows stop resetting to 1.
 */
final class PdoRateLimiter implements RateLimiterInterface
{
    use PdoValueMapping;

    private readonly ProgressiveDelayPolicy $policy;

    public function __construct(
        private readonly PDO $pdo,
        ?ProgressiveDelayPolicy $policy = null,
    ) {
        $this->policy = $policy ?? new ProgressiveDelayPolicy();
    }

    public function check(string $scope, string $identifier): RateLimitDecision
    {
        $this->assertUsable($scope, $identifier);
        $bucket = $this->findBucket(self::bucketKeyFor($scope, $identifier));

        if ($bucket === null) {
            return $this->policy->decisionFor($scope, 0, null, $this->policy->now());
        }

        return $this->policy->decisionFor(
            $scope,
            $bucket['attempts'],
            $bucket['windowStart'],
            $this->policy->now(),
        );
    }

    public function recordFailure(string $scope, string $identifier): RateLimitDecision
    {
        $windowSeconds = $this->assertUsable($scope, $identifier);
        $now = $this->policy->now();
        $nowString = self::formatUtc($now);
        $cutoffString = self::formatUtc($now->modify('-' . $windowSeconds . ' seconds'));
        $keyHash = self::keyHashFor($scope, $identifier);
        $bucketKey = $scope . ':' . $keyHash;

        $this->pdo->beginTransaction();

        try {
            $upsert = $this->pdo->prepare(
                'INSERT INTO rate_limit_counters'
                . ' (bucket_key, scope, key_hash, window_start, attempts, updated_at)'
                . ' VALUES (?, ?, ?, ?, 1, ?)'
                . ' ON DUPLICATE KEY UPDATE'
                . ' attempts = IF(window_start <= ?, 1, attempts + 1),'
                . ' window_start = IF(window_start <= ?, ?, window_start),'
                . ' updated_at = ?',
            );
            $upsert->bindValue(1, $bucketKey, PDO::PARAM_STR);
            $upsert->bindValue(2, $scope, PDO::PARAM_STR);
            $upsert->bindValue(3, $keyHash, PDO::PARAM_STR);
            $upsert->bindValue(4, $nowString, PDO::PARAM_STR);
            $upsert->bindValue(5, $nowString, PDO::PARAM_STR);
            $upsert->bindValue(6, $cutoffString, PDO::PARAM_STR);
            $upsert->bindValue(7, $cutoffString, PDO::PARAM_STR);
            $upsert->bindValue(8, $nowString, PDO::PARAM_STR);
            $upsert->bindValue(9, $nowString, PDO::PARAM_STR);
            $upsert->execute();

            $read = $this->pdo->prepare(
                'SELECT attempts, window_start FROM rate_limit_counters WHERE bucket_key = ?',
            );
            $read->bindValue(1, $bucketKey, PDO::PARAM_STR);
            $read->execute();
            $row = $read->fetch(PDO::FETCH_ASSOC);

            if ($row === false) {
                throw new RuntimeException('Rate limit bucket was missing after its upsert.');
            }

            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $exception;
        }

        return $this->policy->decisionFor(
            $scope,
            self::rowInt($row, 'attempts'),
            self::parseUtc(self::rowString($row, 'window_start')),
            $now,
        );
    }

    public function recordSuccess(string $scope, string $identifier): void
    {
        $this->assertUsable($scope, $identifier);

        $statement = $this->pdo->prepare(
            'DELETE FROM rate_limit_counters WHERE bucket_key = ?',
        );
        $statement->bindValue(1, self::bucketKeyFor($scope, $identifier), PDO::PARAM_STR);
        $statement->execute();
    }

    public function clearBucket(string $scope, string $key): void
    {
        $this->assertUsable($scope, $key);

        $statement = $this->pdo->prepare(
            'DELETE FROM rate_limit_counters WHERE bucket_key = ?',
        );
        $statement->bindValue(1, self::bucketKeyFor($scope, $key), PDO::PARAM_STR);
        $statement->execute();
    }

    public function purgeExpired(DateTimeImmutable $now): int
    {
        $statement = $this->pdo->prepare(
            'DELETE FROM rate_limit_counters WHERE scope = ? AND window_start <= ?',
        );

        $purged = 0;
        foreach (RateLimitScope::cases() as $scope) {
            $windowSeconds = $this->policy->windowSecondsForScope($scope->value);
            $cutoffString = self::formatUtc($now->modify('-' . $windowSeconds . ' seconds'));
            $statement->bindValue(1, $scope->value, PDO::PARAM_STR);
            $statement->bindValue(2, $cutoffString, PDO::PARAM_STR);
            $statement->execute();
            $purged += $statement->rowCount();
        }

        return $purged;
    }

    /**
     * @return array{attempts: int, windowStart: DateTimeImmutable}|null
     */
    private function findBucket(string $bucketKey): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT attempts, window_start FROM rate_limit_counters WHERE bucket_key = ?',
        );
        $statement->bindValue(1, $bucketKey, PDO::PARAM_STR);
        $statement->execute();

        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return [
            'attempts' => self::rowInt($row, 'attempts'),
            'windowStart' => self::parseUtc(self::rowString($row, 'window_start')),
        ];
    }

    private function assertUsable(string $scope, string $identifier): int
    {
        $windowSeconds = $this->policy->windowSecondsForScope($scope);

        if ($identifier === '') {
            throw new InvalidArgumentException('Rate limit identifier must not be empty.');
        }

        return $windowSeconds;
    }

    private static function keyHashFor(string $scope, string $identifier): string
    {
        return hash('sha256', $scope . ':' . $identifier);
    }

    private static function bucketKeyFor(string $scope, string $identifier): string
    {
        return $scope . ':' . self::keyHashFor($scope, $identifier);
    }

    protected static function rowContext(): string
    {
        return 'rate limit column';
    }
}
