<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\RateLimit;

/**
 * The closed list of rate limit buckets.
 *
 * Values are stored verbatim in wow_cms.rate_limit_counters.scope;
 * that column is VARCHAR rather than ENUM so a future scope needs
 * no migration, while ProgressiveDelayPolicy rejects any value
 * that is not listed here.
 */
enum RateLimitScope: string
{
    case LoginIp = 'login_ip';
    case LoginAccount = 'login_account';
    case RegisterIp = 'register_ip';
    case ResetIp = 'reset_ip';
    case ResetAccount = 'reset_account';
    case ToolUnstuck = 'tool_unstuck';
    case ToolMailReturn = 'tool_mail_return';
    case ToolItemRestore = 'tool_item_restore';
    case ToolDump = 'tool_dump';
    case PasswordChange = 'password_change';
    case ToolRename = 'tool_rename';
    case ToolCustomise = 'tool_customise';
    case ToolRaceChange = 'tool_race_change';
    case ToolDeletedRestore = 'tool_deleted_restore';
    case ArmorySearch = 'armory_search';
    case ArmoryView = 'armory_view';
    case PasskeyAuth = 'passkey_auth';
    case OauthIp = 'oauth_ip';
}
