<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tool;

/**
 * Fixed command templates for player SOAP tools.
 *
 * Every slot is either a server-side constant or a value that
 * SoapCommandValidator has checked. Command forms verified against
 * AzerothCore at commit 092e9ba6ff8dc6d861dddd1f31baa9d404381a85
 * (command.sql help strings and the handlers in cs_misc.cpp,
 * cs_send.cpp, cs_mail.cpp, cs_item.cpp and cs_character.cpp): the
 * console handler accepts the leading dot, as does SOAP. The same
 * commit's cs_character.cpp command table also verifies
 * `.character rename $player`, `.character customize $player`,
 * `.character changefaction $player` (no race argument: the handler
 * takes only an optional player identifier and sets
 * AT_LOGIN_CHANGE_FACTION) and `.character deleted list
 * [#guid|$name]` / `.character deleted restore #guid|$name
 * [$newName] [#newAccount]`. The pdump handlers take
 * `.pdump write $filename $playerNameOrGUID` and
 * `.pdump load $filename $account [$characterName] [#characterGUID]`:
 * the second load slot is the destination account, never the
 * character name.
 */
final class SoapCommandTemplates
{
    // Fixed mail wording: player input never becomes a subject or
    // body slot.
    private const string SEND_ITEMS_SUBJECT = 'Returned item';
    private const string SEND_ITEMS_TEXT = 'An item was returned to you.';

    public static function unstuck(string $characterName): string
    {
        return '.unstuck ' . $characterName;
    }

    public static function sendItems(string $characterName, int $itemId, int $count): string
    {
        return '.send items ' . $characterName
            . ' "' . self::SEND_ITEMS_SUBJECT . '"'
            . ' "' . self::SEND_ITEMS_TEXT . '"'
            . ' ' . $itemId . ':' . $count;
    }

    public static function mailReturn(string $characterName, int $mailId): string
    {
        return '.mail return ' . $characterName . ' ' . $mailId;
    }

    public static function itemRestore(int $restoreId, string $characterName): string
    {
        return '.item restore ' . $restoreId . ' ' . $characterName;
    }

    public static function dumpFileName(string $characterName): string
    {
        return mb_strtolower($characterName, 'UTF-8') . '.sql';
    }

    public static function characterDump(string $characterName): string
    {
        return '.pdump write ' . self::dumpFileName($characterName) . ' ' . $characterName;
    }

    public static function pdumpLoad(string $fileName, int $accountId, string $characterName = ''): string
    {
        $command = '.pdump load ' . $fileName . ' ' . $accountId;
        if ($characterName !== '') {
            $command .= ' ' . $characterName;
        }

        return $command;
    }

    public static function renameCharacter(string $characterName): string
    {
        return '.character rename ' . $characterName;
    }

    public static function customiseCharacter(string $characterName): string
    {
        return '.character customize ' . $characterName;
    }

    public static function factionChange(string $characterName): string
    {
        return '.character changefaction ' . $characterName;
    }

    public static function deletedList(string $characterName): string
    {
        return '.character deleted list ' . $characterName;
    }

    public static function deletedRestore(int $characterGuid): string
    {
        return '.character deleted restore ' . $characterGuid;
    }
}
