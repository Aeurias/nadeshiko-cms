<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Settings;

use App\Settings\SettingsFormValues;
use PHPUnit\Framework\TestCase;

final class SettingsFormValuesTest extends TestCase
{
    public function testAnAbsentAppearanceThemeIsSystem(): void
    {
        self::assertSame('system', SettingsFormValues::appearanceTheme([], 'appearance_theme'));
    }

    public function testAppearanceThemesAreAcceptedCaseInsensitivelyAndStoredLowercase(): void
    {
        foreach (['system', 'light', 'dark', 'LIGHT', ' Dark '] as $posted) {
            self::assertSame(
                strtolower(trim($posted)),
                SettingsFormValues::appearanceTheme(['appearance_theme' => $posted], 'appearance_theme'),
                $posted,
            );
        }
    }

    public function testUnknownOrNonStringAppearanceThemesAreRejected(): void
    {
        foreach (['midnight', '', 'darkside', 1, ['dark']] as $posted) {
            self::assertNull(
                SettingsFormValues::appearanceTheme(['appearance_theme' => $posted], 'appearance_theme'),
                is_string($posted) ? $posted : get_debug_type($posted),
            );
        }
    }

    public function testAnAbsentHomeChangelogDisplayIsFull(): void
    {
        self::assertSame('full', SettingsFormValues::homeChangelogDisplay([], 'home_changelog_display'));
    }

    public function testHomeChangelogDisplaysAreAcceptedCaseInsensitivelyAndStoredLowercase(): void
    {
        foreach (['full', 'title', 'hidden', 'TITLE', ' Hidden '] as $posted) {
            self::assertSame(
                strtolower(trim($posted)),
                SettingsFormValues::homeChangelogDisplay(
                    ['home_changelog_display' => $posted],
                    'home_changelog_display',
                ),
                $posted,
            );
        }
    }

    public function testUnknownOrNonStringHomeChangelogDisplaysAreRejected(): void
    {
        foreach (['compact', '', 'summary', 1, ['title']] as $posted) {
            self::assertNull(
                SettingsFormValues::homeChangelogDisplay(
                    ['home_changelog_display' => $posted],
                    'home_changelog_display',
                ),
                is_string($posted) ? $posted : get_debug_type($posted),
            );
        }
    }

    public function testNavOrderKeepsPostedOrderAndAppendsMissingLinks(): void
    {
        self::assertSame(
            'map,connect,armory,boards,changelog,downloads,features,commands',
            SettingsFormValues::navOrder('map,connect,armory,boards,changelog'),
        );
        self::assertSame(
            'changelog,boards,armory,connect,map,downloads,features,commands',
            SettingsFormValues::navOrder('changelog,boards,armory,connect,map'),
        );
    }

    public function testNavOrderDropsUnknownAndDuplicateKeys(): void
    {
        self::assertSame(
            'boards,connect,armory,changelog,map,downloads,features,commands',
            SettingsFormValues::navOrder('boards,boards,nonsense,CONNECT,armory,changelog,map'),
        );
    }

    public function testAnAbsentOrEmptyNavOrderIsTheDefault(): void
    {
        self::assertSame(SettingsFormValues::NAV_ORDER_DEFAULT, SettingsFormValues::navOrder(null));
        self::assertSame(SettingsFormValues::NAV_ORDER_DEFAULT, SettingsFormValues::navOrder(''));
    }
}
