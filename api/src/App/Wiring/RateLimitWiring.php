<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Wiring;

use App\RateLimit\ProgressiveDelayPolicy;
use App\RateLimit\RateLimitScope;
use App\Settings\SiteSettingsService;
use Closure;
use DateTimeImmutable;
use RuntimeException;

final class RateLimitWiring
{
    /**
     * Rate limiting is mandatory in this wiring: disabling it is a
     * wiring error, never a silent null limiter.
     *
     * @param Closure(string): string $environmentValue
     */
    public static function assertEnabled(Closure $environmentValue): void
    {
        if ($environmentValue('RATE_LIMIT_ENABLED') === '0') {
            throw new RuntimeException('RATE_LIMIT_ENABLED=0 is not allowed in production wiring.');
        }
    }

    /**
     * @param Closure(): DateTimeImmutable $clock
     */
    public static function createPolicy(Closure $clock, SiteSettingsService $settings): ProgressiveDelayPolicy
    {
        $overrides = array_filter([
            RateLimitScope::ToolUnstuck->value => $settings->getInt('tool.unstuck.cooldown_seconds', ProgressiveDelayPolicy::TOOL_UNSTUCK_WINDOW_SECONDS),
            RateLimitScope::ToolMailReturn->value => $settings->getInt('tool.mail_return.cooldown_seconds', ProgressiveDelayPolicy::TOOL_MAIL_RETURN_WINDOW_SECONDS),
            RateLimitScope::ToolItemRestore->value => $settings->getInt('tool.item_restore.cooldown_seconds', ProgressiveDelayPolicy::TOOL_ITEM_RESTORE_WINDOW_SECONDS),
            RateLimitScope::ToolDump->value => $settings->getInt('tool.dump.cooldown_seconds', ProgressiveDelayPolicy::TOOL_DUMP_WINDOW_SECONDS),
            RateLimitScope::ToolRename->value => $settings->getInt('tool.rename.cooldown_seconds', ProgressiveDelayPolicy::TOOL_RENAME_WINDOW_SECONDS),
            RateLimitScope::ToolCustomise->value => $settings->getInt('tool.customise.cooldown_seconds', ProgressiveDelayPolicy::TOOL_CUSTOMISE_WINDOW_SECONDS),
            RateLimitScope::ToolRaceChange->value => $settings->getInt('tool.racechange.cooldown_seconds', ProgressiveDelayPolicy::TOOL_RACE_CHANGE_WINDOW_SECONDS),
            RateLimitScope::ToolDeletedRestore->value => $settings->getInt('tool.deletedrestore.cooldown_seconds', ProgressiveDelayPolicy::TOOL_DELETED_RESTORE_WINDOW_SECONDS),
        ], static fn (?int $seconds): bool => $seconds !== null);

        return new ProgressiveDelayPolicy($clock, $overrides);
    }
}
