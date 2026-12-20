<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tool;

use InvalidArgumentException;

/**
 * Slot validation for player SOAP commands.
 *
 * Every value interpolated into a command template has passed one
 * of these checks first. Character names are plain ASCII letters
 * only, so a name can never break out of its template slot.
 */
final class SoapCommandValidator
{
    private const string CHARACTER_NAME_PATTERN = '/^[A-Za-z]{2,12}$/';
    private const int MAX_ITEM_COUNT = 1000;

    public static function actorAccountId(int $actorAccountId): void
    {
        if ($actorAccountId < 1) {
            throw new InvalidArgumentException('Actor account id must be positive.');
        }
    }

    public static function characterName(string $characterName): void
    {
        if (preg_match(self::CHARACTER_NAME_PATTERN, $characterName) !== 1) {
            throw new InvalidArgumentException('Character name is invalid.');
        }
    }

    public static function itemId(int $itemId): void
    {
        if ($itemId < 1) {
            throw new InvalidArgumentException('Item id must be positive.');
        }
    }

    public static function itemCount(int $count): void
    {
        if ($count < 1 || $count > self::MAX_ITEM_COUNT) {
            throw new InvalidArgumentException('Item count must be between 1 and 1000.');
        }
    }

    public static function mailId(int $mailId): void
    {
        if ($mailId < 1) {
            throw new InvalidArgumentException('Mail id must be positive.');
        }
    }

    public static function restoreId(int $restoreId): void
    {
        if ($restoreId < 1) {
            throw new InvalidArgumentException('Restore id must be positive.');
        }
    }

    public static function characterGuid(int $characterGuid): void
    {
        if ($characterGuid < 1) {
            throw new InvalidArgumentException('Character guid must be positive.');
        }
    }

    public static function dumpFileName(string $fileName): void
    {
        if (preg_match('/\A[a-z0-9][a-z0-9_.-]{0,63}\.sql\z/', $fileName) !== 1) {
            throw new InvalidArgumentException('Invalid character.');
        }
    }
}
