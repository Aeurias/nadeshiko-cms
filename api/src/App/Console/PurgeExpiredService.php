<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Console;

use App\Auth\Passkey\PasskeyChallengeRepositoryInterface;
use App\Auth\SecurityEventRepositoryInterface;
use App\Auth\TokenRepositoryInterface;
use App\Auth\WebsiteBanPurgerInterface;
use App\RateLimit\RateLimiterInterface;
use App\Session\SessionRepositoryInterface;
use App\Tool\ToolAuditPurgerInterface;
use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use Throwable;

/**
 * Retention purge across every expiring store in wow_cms.
 *
 * Each store is purged in isolation: one failing store records
 * only its exception class name and never stops the others.
 * The result carries counts and exception class names only.
 * It never carries secrets, identifiers, connection details
 * or exception messages, so it is safe to print as JSON from
 * a console command or a scheduled job.
 */
final class PurgeExpiredService
{
    /**
     * @var Closure(): DateTimeImmutable
     */
    private readonly Closure $clock;

    /**
     * @param Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private readonly TokenRepositoryInterface $tokens,
        private readonly SessionRepositoryInterface $sessions,
        private readonly RateLimiterInterface $rateLimits,
        private readonly SecurityEventRepositoryInterface $securityEvents,
        private readonly PasskeyChallengeRepositoryInterface $passkeyChallenges,
        private readonly ToolAuditPurgerInterface $toolAudit,
        private readonly WebsiteBanPurgerInterface $websiteBans,
        Closure $clock,
    ) {
        $this->clock = $clock;
    }

    /**
     * Delete expired rows from every store and report the counts.
     *
     * The retention cutoff is the clock time minus the retention
     * period; it applies to security events, tool audit rows and
     * expired ban rows, and rows strictly before it are deleted.
     * A retention period below one day is rejected before any
     * store is touched.
     *
     * @return array{security_events: int, sessions: int, tokens: int, rate_limit_buckets: int, passkey_challenges: int, tool_audit: int, website_bans: int, errors: array<string, string>}
     */
    public function purge(int $securityEventRetentionDays = 180): array
    {
        if ($securityEventRetentionDays < 1) {
            throw new InvalidArgumentException('Security event retention days must be at least 1.');
        }

        $now = ($this->clock)();
        $cutoff = $now->modify('-' . $securityEventRetentionDays . ' days');
        $errors = [];

        $tokens = 0;
        try {
            $tokens = $this->tokens->deleteExpired();
        } catch (Throwable $exception) {
            $errors['tokens'] = $exception::class;
        }

        $sessions = 0;
        try {
            $sessions = $this->sessions->deleteExpired($now);
        } catch (Throwable $exception) {
            $errors['sessions'] = $exception::class;
        }

        $rateLimitBuckets = 0;
        try {
            $rateLimitBuckets = $this->rateLimits->purgeExpired($now);
        } catch (Throwable $exception) {
            $errors['rate_limit_buckets'] = $exception::class;
        }

        $passkeyChallenges = 0;
        try {
            $passkeyChallenges = $this->passkeyChallenges->deleteExpired($now);
        } catch (Throwable $exception) {
            $errors['passkey_challenges'] = $exception::class;
        }

        $securityEvents = 0;
        try {
            $securityEvents = $this->securityEvents->purgeExpired($cutoff);
        } catch (Throwable $exception) {
            $errors['security_events'] = $exception::class;
        }

        $toolAudit = 0;
        try {
            $toolAudit = $this->toolAudit->purgeBefore($cutoff);
        } catch (Throwable $exception) {
            $errors['tool_audit'] = $exception::class;
        }

        $websiteBans = 0;
        try {
            $websiteBans = $this->websiteBans->purgeExpiredBefore($cutoff);
        } catch (Throwable $exception) {
            $errors['website_bans'] = $exception::class;
        }

        return [
            'security_events' => $securityEvents,
            'sessions' => $sessions,
            'tokens' => $tokens,
            'rate_limit_buckets' => $rateLimitBuckets,
            'passkey_challenges' => $passkeyChallenges,
            'tool_audit' => $toolAudit,
            'website_bans' => $websiteBans,
            'errors' => $errors,
        ];
    }
}
