<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\App\Console\PurgeExpiredService;
use App\Auth\Passkey\PasskeyService;
use App\Auth\SecurityEventRecord;
use App\Auth\SecurityEventRepositoryInterface;
use App\Auth\SecurityEventType;
use App\Auth\TokenPurpose;
use App\Auth\TokenRecord;
use App\Auth\TokenRepositoryInterface;
use App\Auth\WebsiteBanPurgerInterface;
use App\RateLimit\InMemoryRateLimiter;
use App\RateLimit\ProgressiveDelayPolicy;
use App\Session\SessionRecord;
use App\Tests\Auth\InMemorySessionRepository;
use App\Tests\Auth\Passkey\FakePasskeyChallengeRepository;
use App\Tool\ToolAuditPurgerInterface;
use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class PurgeExpiredServiceTest extends TestCase
{
    private DateTimeImmutable $now;

    private DateTimeImmutable $rateNow;

    protected function setUp(): void
    {
        $this->now = new DateTimeImmutable('2026-12-16T12:00:00+00:00');
        $this->rateNow = $this->now;
    }

    public function testPurgeReturnsCountsForEveryStore(): void
    {
        $tokens = new PurgeCountingTokenRepository(deleteExpiredResult: 3);
        $sessions = $this->seededSessions();
        $rateLimits = $this->seededRateLimiter();
        $securityEvents = new PurgeFakeSecurityEventRepository(purgeResult: 4);

        $result = $this->service($tokens, $sessions, $rateLimits, $securityEvents)->purge();

        self::assertSame(
            [
                'security_events' => 4,
                'sessions' => 2,
                'tokens' => 3,
                'rate_limit_buckets' => 2,
                'passkey_challenges' => 0,
                'tool_audit' => 0,
                'website_bans' => 0,
                'errors' => [],
            ],
            $result,
        );
        self::assertSame(1, $tokens->deleteExpiredCalls);
        self::assertSame(1, $securityEvents->purgeExpiredCalls);
        self::assertSame(1, $sessions->count());
        self::assertNotNull($sessions->findByTokenHash(str_repeat('c', 64)));
        self::assertNull($sessions->findByTokenHash(str_repeat('a', 64)));
        self::assertNull($sessions->findByTokenHash(str_repeat('b', 64)));
        self::assertSame(1, $rateLimits->check('login_ip', '203.0.113.11')->attempts);
    }

    public function testDefaultRetentionCutoffIs180DaysBeforeTheClock(): void
    {
        $securityEvents = new PurgeFakeSecurityEventRepository(purgeResult: 4);

        $this->service(
            new PurgeCountingTokenRepository(),
            new InMemorySessionRepository(),
            new InMemoryRateLimiter(new ProgressiveDelayPolicy($this->rateClock())),
            $securityEvents,
        )->purge();

        $expected = $this->now->modify('-180 days');
        $cutoff = $securityEvents->lastCutoff;
        self::assertNotNull($cutoff);
        self::assertEquals($expected, $cutoff);
        self::assertSame($expected->getTimestamp(), $cutoff->getTimestamp());
    }

    public function testRequestedRetentionDaysSetsTheSecurityEventCutoff(): void
    {
        $securityEvents = new PurgeFakeSecurityEventRepository(purgeResult: 1);

        $this->service(
            new PurgeCountingTokenRepository(),
            new InMemorySessionRepository(),
            new InMemoryRateLimiter(new ProgressiveDelayPolicy($this->rateClock())),
            $securityEvents,
        )->purge(30);

        self::assertEquals($this->now->modify('-30 days'), $securityEvents->lastCutoff);
    }

    public function testInvalidRetentionDaysThrowsAndDeletesNothing(): void
    {
        $tokens = new PurgeCountingTokenRepository(deleteExpiredResult: 3);
        $sessions = $this->seededSessions();
        $rateLimits = $this->seededRateLimiter();
        $securityEvents = new PurgeFakeSecurityEventRepository(purgeResult: 4);
        $service = $this->service($tokens, $sessions, $rateLimits, $securityEvents);

        foreach ([0, -1] as $days) {
            try {
                $service->purge($days);
                self::fail('Expected InvalidArgumentException for retention days ' . $days . '.');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        self::assertSame(0, $tokens->deleteExpiredCalls);
        self::assertSame(0, $securityEvents->purgeExpiredCalls);
        self::assertNull($securityEvents->lastCutoff);
        self::assertSame(3, $sessions->count());

        $result = $service->purge();
        self::assertSame(2, $result['sessions']);
        self::assertSame(2, $result['rate_limit_buckets']);
    }

    public function testOneThrowingStoreLeavesTheOthersPurged(): void
    {
        $tokens = new PurgeCountingTokenRepository(deleteExpiredResult: 3, throwsOnDeleteExpired: true);
        $sessions = $this->seededSessions();
        $rateLimits = $this->seededRateLimiter();
        $securityEvents = new PurgeFakeSecurityEventRepository(purgeResult: 4);

        $result = $this->service($tokens, $sessions, $rateLimits, $securityEvents)->purge();

        self::assertSame(0, $result['tokens']);
        self::assertSame(2, $result['sessions']);
        self::assertSame(2, $result['rate_limit_buckets']);
        self::assertSame(4, $result['security_events']);
        self::assertSame(['tokens' => RuntimeException::class], $result['errors']);
        self::assertSame(1, $tokens->deleteExpiredCalls);
        self::assertSame(1, $sessions->count());
        self::assertNotNull($sessions->findByTokenHash(str_repeat('c', 64)));
        self::assertEquals($this->now->modify('-180 days'), $securityEvents->lastCutoff);
    }

    public function testPurgeCountsAndDeletesOnlyExpiredPasskeyChallenges(): void
    {
        $challenges = new FakePasskeyChallengeRepository();
        $challenges->save(null, PasskeyService::PURPOSE_AUTHENTICATION, 'expired', $this->now->modify('-1 second'));
        $challenges->save(null, PasskeyService::PURPOSE_AUTHENTICATION, 'at-expiry', $this->now);
        $challenges->save(42, PasskeyService::PURPOSE_REGISTRATION, 'live', $this->now->modify('+1 second'));

        $result = $this->service(
            new PurgeCountingTokenRepository(),
            new InMemorySessionRepository(),
            new InMemoryRateLimiter(new ProgressiveDelayPolicy($this->rateClock())),
            new PurgeFakeSecurityEventRepository(),
            $challenges,
        )->purge();

        self::assertSame(2, $result['passkey_challenges']);
        self::assertCount(1, $challenges->records);
        self::assertSame('live', $challenges->records[0]->challenge);
    }

    public function testResultIsJsonSerializableAndCarriesNoSecrets(): void
    {
        $tokens = new PurgeCountingTokenRepository(deleteExpiredResult: 3, throwsOnDeleteExpired: true);
        $sessions = $this->seededSessions();
        $rateLimits = $this->seededRateLimiter();
        $securityEvents = new PurgeFakeSecurityEventRepository(purgeResult: 4);

        $result = $this->service($tokens, $sessions, $rateLimits, $securityEvents)->purge();

        $encoded = json_encode($result, JSON_PRETTY_PRINT);
        self::assertIsString($encoded);
        self::assertStringNotContainsString('hunter2', $encoded);
        self::assertStringNotContainsString('should-never-appear', $encoded);
        self::assertSame(
            [
                'security_events' => 4,
                'sessions' => 2,
                'tokens' => 0,
                'rate_limit_buckets' => 2,
                'passkey_challenges' => 0,
                'tool_audit' => 0,
                'website_bans' => 0,
                'errors' => ['tokens' => 'RuntimeException'],
            ],
            json_decode($encoded, true),
        );
    }

    private function service(
        TokenRepositoryInterface $tokens,
        InMemorySessionRepository $sessions,
        InMemoryRateLimiter $rateLimits,
        SecurityEventRepositoryInterface $securityEvents,
        ?FakePasskeyChallengeRepository $passkeyChallenges = null,
    ): PurgeExpiredService {
        return new PurgeExpiredService(
            $tokens,
            $sessions,
            $rateLimits,
            $securityEvents,
            $passkeyChallenges ?? new FakePasskeyChallengeRepository(),
            new PurgeFakeToolAudit(),
            new PurgeFakeWebsiteBans(),
            fn (): DateTimeImmutable => $this->now,
        );
    }

    private function seededSessions(): InMemorySessionRepository
    {
        $sessions = new InMemorySessionRepository();
        $sessions->create($this->sessionRecord(
            str_repeat('a', 64),
            $this->now->modify('-1 second'),
            $this->now->modify('+7200 seconds'),
        ));
        $sessions->create($this->sessionRecord(
            str_repeat('b', 64),
            $this->now->modify('+7200 seconds'),
            $this->now,
        ));
        $sessions->create($this->sessionRecord(
            str_repeat('c', 64),
            $this->now->modify('+3600 seconds'),
            $this->now->modify('+7200 seconds'),
        ));

        return $sessions;
    }

    private function seededRateLimiter(): InMemoryRateLimiter
    {
        $limiter = new InMemoryRateLimiter(new ProgressiveDelayPolicy($this->rateClock()));

        $this->rateNow = $this->now->modify('-7200 seconds');
        $limiter->recordFailure('login_ip', '203.0.113.10');
        $limiter->recordFailure('register_ip', '203.0.113.10');

        $this->rateNow = $this->now;
        $limiter->recordFailure('login_ip', '203.0.113.11');

        return $limiter;
    }

    /**
     * @return Closure(): DateTimeImmutable
     */
    private function rateClock(): Closure
    {
        return function (): DateTimeImmutable {
            return $this->rateNow;
        };
    }

    private function sessionRecord(
        string $tokenHash,
        DateTimeImmutable $idleExpiresAt,
        DateTimeImmutable $absoluteExpiresAt,
    ): SessionRecord {
        return new SessionRecord(
            tokenHash: $tokenHash,
            accountId: 42,
            authMethod: 'password',
            csrfTokenHash: null,
            createdAt: $this->now->modify('-3600 seconds'),
            lastActivityAt: $this->now->modify('-3600 seconds'),
            idleExpiresAt: $idleExpiresAt,
            absoluteExpiresAt: $absoluteExpiresAt,
        );
    }
}

final class PurgeCountingTokenRepository implements TokenRepositoryInterface
{
    public int $deleteExpiredCalls = 0;

    public function __construct(
        private readonly int $deleteExpiredResult = 3,
        private readonly bool $throwsOnDeleteExpired = false,
    ) {
    }

    public function save(
        string $username,
        TokenPurpose $purpose,
        string $tokenHash,
        DateTimeImmutable $expiresAt,
        ?string $email = null,
    ): int {
        return 1;
    }

    public function findActive(
        string $username,
        TokenPurpose $purpose,
        string $tokenHash,
    ): ?TokenRecord {
        return null;
    }

    public function findActiveByHash(TokenPurpose $purpose, string $tokenHash): ?TokenRecord
    {
        return null;
    }

    public function consume(int $id): bool
    {
        return false;
    }

    public function deleteActiveForUsername(string $username, TokenPurpose $purpose): void
    {
    }

    public function replaceActive(
        string $username,
        TokenPurpose $purpose,
        string $tokenHash,
        DateTimeImmutable $expiresAt,
        ?string $email = null,
    ): int {
        return 1;
    }

    public function deleteAllForUsername(string $canonicalUsername): int
    {
        return 0;
    }

    public function countForUsername(string $canonicalUsername): int
    {
        return 0;
    }

    public function deleteExpired(): int
    {
        $this->deleteExpiredCalls++;

        if ($this->throwsOnDeleteExpired) {
            throw new RuntimeException('hunter2 should-never-appear');
        }

        return $this->deleteExpiredResult;
    }
}

final class PurgeFakeSecurityEventRepository implements SecurityEventRepositoryInterface
{
    public ?DateTimeImmutable $lastCutoff = null;

    public int $purgeExpiredCalls = 0;

    public function __construct(
        private readonly int $purgeResult = 4,
    ) {
    }

    public function record(
        ?int $accountId,
        ?string $canonicalUsername,
        SecurityEventType $type,
        ?string $authMethod,
        ?string $ipAddress,
        ?string $userAgent,
    ): int {
        return 1;
    }

    /**
     * @return list<SecurityEventRecord>
     */
    public function listForAccount(int $accountId, int $limit = 50, int $offset = 0): array
    {
        return [];
    }


    public function listForAccountAfter(
        int $accountId,
        int $limit,
        ?\App\Auth\SecurityEventRecord $cursor = null,
    ): array {
        return [];
    }

    public function anonymizeForAccount(int $accountId): int
    {
        return 0;
    }

    public function purgeExpired(DateTimeImmutable $before): int
    {
        $this->purgeExpiredCalls++;
        $this->lastCutoff = $before;

        return $this->purgeResult;
    }
}

final class PurgeFakeToolAudit implements ToolAuditPurgerInterface
{
    public int $purgeCalls = 0;

    public ?DateTimeImmutable $lastCutoff = null;

    public function __construct(private readonly int $purgeResult = 0)
    {
    }

    public function purgeBefore(DateTimeImmutable $cutoff): int
    {
        $this->purgeCalls++;
        $this->lastCutoff = $cutoff;

        return $this->purgeResult;
    }
}

final class PurgeFakeWebsiteBans implements WebsiteBanPurgerInterface
{
    public int $purgeCalls = 0;

    public ?DateTimeImmutable $lastCutoff = null;

    public function __construct(private readonly int $purgeResult = 0)
    {
    }

    public function purgeExpiredBefore(DateTimeImmutable $cutoff): int
    {
        $this->purgeCalls++;
        $this->lastCutoff = $cutoff;

        return $this->purgeResult;
    }
}
