<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Announcements;

/**
 * The kind of an announcement row.
 *
 * Values mirror the type column in
 * database/015_announcements.sql exactly. 'changelog' folds
 * the realm changelog into the announcements table, so one
 * admin page publishes both.
 */
enum AnnouncementType: string
{
    case Announcement = 'announcement';
    case Changelog = 'changelog';

    public function label(): string
    {
        return match ($this) {
            self::Announcement => 'Announcement',
            self::Changelog => 'Changelog',
        };
    }
}
