<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\RateLimit;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Pure thresholds for progressive delay, with the clock injected.
 *
 * Delay table within one window:
 * attempts 1-2 no delay, 3 delay 2 s, 4 delay 5 s, 5 delay 15 s,
 * 6 delay 30 s, 7 or more delay 60 s (the cap). Sign-in and OAuth
 * scopes get a longer free run before the ladder starts, so a
 * mistyped password or a few failed provider attempts do not lock
 * a person out: attempts 1-9 no delay, 10 delay 2 s, 11 delay 5 s,
 * 12 delay 15 s, 13 delay 30 s, 14 or more delay 60 s. There is no
 * hard lockout: the counter keeps rising but the delay never passes
 * the cap, and the bucket resets when its window expires.
 *
 * The player tool scopes use this same ladder over their own
 * windows, so a first use is always allowed and repeats inside
 * the window are progressively delayed. The tool windows below
 * are code defaults; a settings screen may replace
 * them later.
 *
 * A window is expired at exactly windowStart + window seconds:
 * an attempt at that instant starts a fresh window.
 */
final class ProgressiveDelayPolicy
{
    public const int LOGIN_IP_WINDOW_SECONDS = 900;
    public const int LOGIN_ACCOUNT_WINDOW_SECONDS = 900;
    public const int REGISTER_IP_WINDOW_SECONDS = 3600;
    public const int RESET_IP_WINDOW_SECONDS = 900;
    public const int RESET_ACCOUNT_WINDOW_SECONDS = 3600;
    public const int TOOL_UNSTUCK_WINDOW_SECONDS = 60;
    public const int TOOL_MAIL_RETURN_WINDOW_SECONDS = 300;
    public const int TOOL_ITEM_RESTORE_WINDOW_SECONDS = 3600;
    public const int TOOL_DUMP_WINDOW_SECONDS = 86400;
    public const int PASSWORD_CHANGE_WINDOW_SECONDS = 900;
    public const int TOOL_RENAME_WINDOW_SECONDS = 2592000;
    public const int TOOL_CUSTOMISE_WINDOW_SECONDS = 2592000;
    public const int TOOL_RACE_CHANGE_WINDOW_SECONDS = 2592000;
    public const int TOOL_DELETED_RESTORE_WINDOW_SECONDS = 86400;
    public const int ARMORY_SEARCH_WINDOW_SECONDS = 60;
    public const int ARMORY_VIEW_WINDOW_SECONDS = 60;
    public const int PASSKEY_AUTH_WINDOW_SECONDS = 300;
    public const int OAUTH_IP_WINDOW_SECONDS = 60;

    public const int MAX_DELAY_SECONDS = 60;

    private const int AUTH_FREE_ATTEMPTS = 9;

    private const int ARMORY_VIEW_FREE_ATTEMPTS = 60;

    /**
     * @var Closure(): DateTimeImmutable
     */
    private readonly Closure $clock;

    /**
     * @var array<string, int>
     */
    private readonly array $windowOverrides;

    /**
     * @param null|Closure(): DateTimeImmutable $clock
     * @param array<string, int> $windowOverrides Per-scope window seconds keyed by RateLimitScope value
     */
    public function __construct(?Closure $clock = null, array $windowOverrides = [])
    {
        foreach ($windowOverrides as $scope => $seconds) {
            if (RateLimitScope::tryFrom($scope) === null) {
                throw new InvalidArgumentException('Rate limit window override scope is invalid.');
            }
            if ($seconds < 1) {
                throw new InvalidArgumentException('Rate limit window override must be positive.');
            }
        }

        $this->windowOverrides = $windowOverrides;
        $this->clock = $clock ?? static fn (): DateTimeImmutable => new DateTimeImmutable(
            'now',
            new DateTimeZone('UTC'),
        );
    }

    public function now(): DateTimeImmutable
    {
        return ($this->clock)();
    }

    public function windowSecondsForScope(string $scope): int
    {
        if (isset($this->windowOverrides[$scope])) {
            return $this->windowOverrides[$scope];
        }

        return match (self::scopeFromString($scope)) {
            RateLimitScope::LoginIp => self::LOGIN_IP_WINDOW_SECONDS,
            RateLimitScope::LoginAccount => self::LOGIN_ACCOUNT_WINDOW_SECONDS,
            RateLimitScope::RegisterIp => self::REGISTER_IP_WINDOW_SECONDS,
            RateLimitScope::ResetIp => self::RESET_IP_WINDOW_SECONDS,
            RateLimitScope::ResetAccount => self::RESET_ACCOUNT_WINDOW_SECONDS,
            RateLimitScope::ToolUnstuck => self::TOOL_UNSTUCK_WINDOW_SECONDS,
            RateLimitScope::ToolMailReturn => self::TOOL_MAIL_RETURN_WINDOW_SECONDS,
            RateLimitScope::ToolItemRestore => self::TOOL_ITEM_RESTORE_WINDOW_SECONDS,
            RateLimitScope::ToolDump => self::TOOL_DUMP_WINDOW_SECONDS,
            RateLimitScope::PasswordChange => self::PASSWORD_CHANGE_WINDOW_SECONDS,
            RateLimitScope::ToolRename => self::TOOL_RENAME_WINDOW_SECONDS,
            RateLimitScope::ToolCustomise => self::TOOL_CUSTOMISE_WINDOW_SECONDS,
            RateLimitScope::ToolRaceChange => self::TOOL_RACE_CHANGE_WINDOW_SECONDS,
            RateLimitScope::ToolDeletedRestore => self::TOOL_DELETED_RESTORE_WINDOW_SECONDS,
            RateLimitScope::ArmorySearch => self::ARMORY_SEARCH_WINDOW_SECONDS,
            RateLimitScope::ArmoryView => self::ARMORY_VIEW_WINDOW_SECONDS,
            RateLimitScope::PasskeyAuth => self::PASSKEY_AUTH_WINDOW_SECONDS,
            RateLimitScope::OauthIp => self::OAUTH_IP_WINDOW_SECONDS,
        };
    }

    public function delaySecondsForAttempts(int $attempts): int
    {
        if ($attempts < 0) {
            throw new InvalidArgumentException('Rate limit attempts must not be negative.');
        }

        if ($attempts <= 2) {
            return 0;
        }

        return match ($attempts) {
            3 => 2,
            4 => 5,
            5 => 15,
            6 => 30,
            default => self::MAX_DELAY_SECONDS,
        };
    }

    public function delaySecondsForScopeAttempts(string $scope, int $attempts): int
    {
        if ($attempts < 0) {
            throw new InvalidArgumentException('Rate limit attempts must not be negative.');
        }

        $freeAttempts = $this->freeAttemptsForScope($scope);
        if ($attempts <= $freeAttempts) {
            return 0;
        }

        return match ($attempts - $freeAttempts) {
            1 => 2,
            2 => 5,
            3 => 15,
            4 => 30,
            default => self::MAX_DELAY_SECONDS,
        };
    }

    public function isWindowExpired(
        string $scope,
        DateTimeImmutable $windowStart,
        DateTimeImmutable $now,
    ): bool {
        $windowSeconds = $this->windowSecondsForScope($scope);

        return $now->getTimestamp() >= $windowStart->getTimestamp() + $windowSeconds;
    }

    /**
     * Decision for a stored counter. A missing or expired window
     * counts as zero attempts, whatever the stored counter says.
     */
    public function decisionFor(
        string $scope,
        int $attempts,
        ?DateTimeImmutable $windowStart,
        DateTimeImmutable $now,
    ): RateLimitDecision {
        // Validate the scope even when no bucket exists yet.
        $this->windowSecondsForScope($scope);

        if ($attempts < 0) {
            throw new InvalidArgumentException('Rate limit attempts must not be negative.');
        }

        if ($windowStart === null || $this->isWindowExpired($scope, $windowStart, $now)) {
            return new RateLimitDecision(
                allowed: true,
                retryAfterSeconds: 0,
                attempts: 0,
            );
        }

        $delaySeconds = $this->delaySecondsForScopeAttempts($scope, $attempts);

        return new RateLimitDecision(
            allowed: $delaySeconds === 0,
            retryAfterSeconds: $delaySeconds,
            attempts: $attempts,
        );
    }

    private function freeAttemptsForScope(string $scope): int
    {
        return match (self::scopeFromString($scope)) {
            RateLimitScope::LoginIp,
            RateLimitScope::LoginAccount,
            RateLimitScope::OauthIp => self::AUTH_FREE_ATTEMPTS,
            RateLimitScope::ArmoryView => self::ARMORY_VIEW_FREE_ATTEMPTS,
            default => 2,
        };
    }

    private static function scopeFromString(string $scope): RateLimitScope
    {
        $parsed = RateLimitScope::tryFrom($scope);
        if ($parsed === null) {
            throw new InvalidArgumentException('Unknown rate limit scope "' . $scope . '".');
        }

        return $parsed;
    }
}
