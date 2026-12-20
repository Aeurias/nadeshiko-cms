<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

/**
 * The messages the player tools page shows for a tool answer.
 *
 * Actions redirect with a code (?notice= or ?error=) and the page
 * turns it into text here, so nothing from the query string is ever
 * rendered directly.
 */
final class PlayerToolMessages
{
    private const array NOTICES = [
        'unstuck' => 'Done. Your character was moved to its hearth location.',
        'mail_returned' => 'Done. The mail was returned to its sender.',
        'item_restored' => 'Done. The item was restored.',
        'dump_written' => 'Done. A character dump was written on the server. Ask an admin for the file if you need a copy.',
        'rename_queued' => 'Rename queued. Choose the new name in the game client at your next login.',
        'customise_queued' => 'Appearance change queued. Pick the new look in the game client at your next login.',
        'race_change_queued' => 'Race change queued. It happens in the game client at your next login.',
        'deleted_restored' => 'Done. The character was restored.',
        'done' => 'Done.',
    ];

    private const array ERRORS = [
        'authentication_required' => 'Sign in again to continue.',
        'csrf_failed' => 'This page has gone stale. Reload the page, then try again.',
        'tool_disabled' => 'That tool is turned off on this site.',
        'rate_limited' => 'You have used that tool too often. Wait a moment, then try again.',
        'tool_unavailable' => 'That tool is not available right now.',
        'invalid_character' => 'Choose one of your characters.',
        'invalid_mail' => 'Choose a mail from the list.',
        'invalid_restore' => 'Choose an item from the list.',
        'character_not_found' => 'That character could not be found on your account.',
        'tool_failed' => 'The server did not complete the action. Try again later.',
    ];

    public static function notice(string $code): string
    {
        return self::NOTICES[$code] ?? '';
    }

    public static function error(string $code): string
    {
        return self::ERRORS[$code] ?? '';
    }

    /**
     * The at_login bits the client turns into service screens at the
     * next character selection, in the order the game presents them.
     * Other bits (resurrect, achievement recheck) are internal and
     * are left out.
     *
     * @return list<string>
     */
    public static function pendingChanges(int $atLogin): array
    {
        $labels = [];
        foreach ([
            0x001 => 'Rename',
            0x008 => 'Appearance change',
            0x040 => 'Faction change',
            0x080 => 'Race change',
        ] as $bit => $label) {
            if (($atLogin & $bit) !== 0) {
                $labels[] = $label;
            }
        }

        return $labels;
    }
}
