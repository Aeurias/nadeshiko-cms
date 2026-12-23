<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\RateLimit;

use App\RateLimit\ProgressiveDelayPolicy;
use App\RateLimit\RateLimitDecision;
use App\RateLimit\RateLimitScope;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ProgressiveDelayPolicyTest extends TestCase
{
    private DateTimeImmutable $windowStart;

    private ProgressiveDelayPolicy $policy;

    protected function setUp(): void
    {
        $this->windowStart = new DateTimeImmutable('2026-12-15T12:00:00+00:00');
        $fixedNow = $this->windowStart;
        $this->policy = new ProgressiveDelayPolicy(
            static fn (): DateTimeImmutable => $fixedNow,
        );
    }

    public function testDelayTableMatchesTheProgressiveThresholds(): void
    {
        $expectedByAttempts = [
            0 => 0,
            1 => 0,
            2 => 0,
            3 => 2,
            4 => 5,
            5 => 15,
            6 => 30,
            7 => 60,
            8 => 60,
            100 => 60,
        ];

        foreach ($expectedByAttempts as $attempts => $expectedDelay) {
            self::assertSame(
                $expectedDelay,
                $this->policy->delaySecondsForAttempts($attempts),
                'Unexpected delay for ' . $attempts . ' attempts.',
            );
        }
    }

    public function testDelayNeverPassesTheCap(): void
    {
        self::assertSame(
            ProgressiveDelayPolicy::MAX_DELAY_SECONDS,
            $this->policy->delaySecondsForAttempts(1000),
        );
    }

    public function testNegativeAttemptsAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->policy->delaySecondsForAttempts(-1);
    }

    public function testWindowOverridesReplaceDefaults(): void
    {
        $policy = new ProgressiveDelayPolicy(null, ['tool_unstuck' => 120]);

        self::assertSame(120, $policy->windowSecondsForScope(RateLimitScope::ToolUnstuck->value));
        self::assertSame(
            ProgressiveDelayPolicy::TOOL_MAIL_RETURN_WINDOW_SECONDS,
            $policy->windowSecondsForScope(RateLimitScope::ToolMailReturn->value),
        );
    }

    public function testWindowOverrideRejectsUnknownScopeAndNonPositiveWindow(): void
    {
        try {
            new ProgressiveDelayPolicy(null, ['not_a_scope' => 10]);
            self::fail('Unknown scope override must throw.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Rate limit window override scope is invalid.', $exception->getMessage());
        }

        try {
            new ProgressiveDelayPolicy(null, ['tool_unstuck' => 0]);
            self::fail('Non-positive window override must throw.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Rate limit window override must be positive.', $exception->getMessage());
        }
    }

    public function testPerScopeWindowsUseTheChosenDefaults(): void
    {
        self::assertSame(900, $this->policy->windowSecondsForScope(RateLimitScope::LoginIp->value));
        self::assertSame(900, $this->policy->windowSecondsForScope(RateLimitScope::LoginAccount->value));
        self::assertSame(3600, $this->policy->windowSecondsForScope(RateLimitScope::RegisterIp->value));
        self::assertSame(900, $this->policy->windowSecondsForScope(RateLimitScope::ResetIp->value));
        self::assertSame(3600, $this->policy->windowSecondsForScope(RateLimitScope::ResetAccount->value));
        self::assertSame(60, $this->policy->windowSecondsForScope(RateLimitScope::ArmorySearch->value));
        self::assertSame(300, $this->policy->windowSecondsForScope(RateLimitScope::PasskeyAuth->value));
    }

    public function testScopeWindowConstantsMatchThePolicyWindows(): void
    {
        self::assertSame(
            ProgressiveDelayPolicy::LOGIN_IP_WINDOW_SECONDS,
            $this->policy->windowSecondsForScope('login_ip'),
        );
        self::assertSame(
            ProgressiveDelayPolicy::REGISTER_IP_WINDOW_SECONDS,
            $this->policy->windowSecondsForScope('register_ip'),
        );
        self::assertSame(
            ProgressiveDelayPolicy::RESET_ACCOUNT_WINDOW_SECONDS,
            $this->policy->windowSecondsForScope('reset_account'),
        );
    }

    public function testUnknownScopeIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->policy->windowSecondsForScope('login_everything');
    }

    public function testUnknownScopeIsRejectedEvenWithoutAWindow(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->policy->decisionFor('no_such_scope', 0, null, $this->windowStart);
    }

    public function testInjectedClockSuppliesNow(): void
    {
        self::assertSame(
            $this->windowStart->getTimestamp(),
            $this->policy->now()->getTimestamp(),
        );
    }

    public function testDecisionForMissingWindowAllowsWithNoAttempts(): void
    {
        $decision = $this->policy->decisionFor('login_ip', 9, null, $this->windowStart);

        self::assertTrue($decision->allowed);
        self::assertSame(0, $decision->retryAfterSeconds);
        self::assertSame(0, $decision->attempts);
    }

    public function testArmoryViewAllowsSixtyViewsThenDelays(): void
    {
        $insideWindow = $this->windowStart->modify('+30 seconds');

        $free = $this->policy->decisionFor('armory_view', 60, $this->windowStart, $insideWindow);
        self::assertTrue($free->allowed);
        self::assertSame(0, $free->retryAfterSeconds);

        $delayed = $this->policy->decisionFor('armory_view', 61, $this->windowStart, $insideWindow);
        self::assertFalse($delayed->allowed);
        self::assertSame(2, $delayed->retryAfterSeconds);
        self::assertSame(60, $this->policy->windowSecondsForScope(RateLimitScope::ArmoryView->value));
    }

    public function testDecisionInsideWindowUsesTheDelayTable(): void
    {
        $insideWindow = $this->windowStart->modify('+899 seconds');

        $free = $this->policy->decisionFor('login_ip', 2, $this->windowStart, $insideWindow);
        self::assertTrue($free->allowed);
        self::assertSame(0, $free->retryAfterSeconds);
        self::assertSame(2, $free->attempts);

        $delayed = $this->policy->decisionFor('login_ip', 12, $this->windowStart, $insideWindow);
        self::assertFalse($delayed->allowed);
        self::assertSame(15, $delayed->retryAfterSeconds);
        self::assertSame(12, $delayed->attempts);

        $genericDelayed = $this->policy->decisionFor('register_ip', 5, $this->windowStart, $insideWindow);
        self::assertFalse($genericDelayed->allowed);
        self::assertSame(15, $genericDelayed->retryAfterSeconds);
    }

    public function testAuthScopesHaveNineFreeAttemptsBeforeTheLadder(): void
    {
        $insideWindow = $this->windowStart->modify('+10 seconds');

        foreach ([
            9 => [true, 0],
            10 => [false, 2],
            11 => [false, 5],
            12 => [false, 15],
            13 => [false, 30],
            14 => [false, 60],
            100 => [false, 60],
        ] as $attempts => [$allowed, $delay]) {
            foreach (['login_ip', 'login_account', 'oauth_ip'] as $scope) {
                $decision = $this->policy->decisionFor($scope, $attempts, $this->windowStart, $insideWindow);
                self::assertSame($allowed, $decision->allowed, $scope . ' at ' . $attempts);
                self::assertSame($delay, $decision->retryAfterSeconds, $scope . ' at ' . $attempts);
            }
        }
    }

    public function testWindowExpiresExactlyAtStartPlusWindow(): void
    {
        $justInside = $this->windowStart->modify('+899 seconds');
        $atBoundary = $this->windowStart->modify('+900 seconds');

        self::assertFalse($this->policy->isWindowExpired('login_ip', $this->windowStart, $justInside));
        self::assertTrue($this->policy->isWindowExpired('login_ip', $this->windowStart, $atBoundary));

        $atBoundaryDecision = $this->policy->decisionFor('login_ip', 7, $this->windowStart, $atBoundary);
        self::assertTrue($atBoundaryDecision->allowed);
        self::assertSame(0, $atBoundaryDecision->retryAfterSeconds);
        self::assertSame(0, $atBoundaryDecision->attempts);
    }

    public function testLongerScopeWindowOutlivesTheLoginWindow(): void
    {
        $afterLoginWindow = $this->windowStart->modify('+1800 seconds');

        self::assertTrue(
            $this->policy->isWindowExpired('login_ip', $this->windowStart, $afterLoginWindow),
        );
        self::assertFalse(
            $this->policy->isWindowExpired('register_ip', $this->windowStart, $afterLoginWindow),
        );
        self::assertFalse(
            $this->policy->isWindowExpired('reset_account', $this->windowStart, $afterLoginWindow),
        );
    }

    public function testDecisionRejectsInconsistentValues(): void
    {
        try {
            new RateLimitDecision(allowed: true, retryAfterSeconds: 5, attempts: 3);
            self::fail('Expected InvalidArgumentException for an allowed decision with a delay.');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            new RateLimitDecision(allowed: false, retryAfterSeconds: 0, attempts: 3);
            self::fail('Expected InvalidArgumentException for a blocked decision with no delay.');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            new RateLimitDecision(allowed: true, retryAfterSeconds: 0, attempts: -1);
            self::fail('Expected InvalidArgumentException for negative attempts.');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }
    }
}
