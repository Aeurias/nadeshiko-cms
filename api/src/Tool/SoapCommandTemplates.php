<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tool;

/**
 * Fixed SOAP command strings. Every slot is a constant or a
 * checked value. The executor holds a GM credential, so no
 * free-text slot ever goes in here. Forms checked against
 * AzerothCore 092e9ba6. In pdump load, slot 2 is the destination
 * account, never the character name.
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
