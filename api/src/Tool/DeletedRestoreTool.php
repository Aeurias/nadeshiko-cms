<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tool;

/**
 * Player deleted-character restore tool.
 *
 * A soft-deleted character is absent from the characters
 * table, so ownership cannot be checked through
 * CharacterRepositoryInterface. Instead this tool first runs
 * `.character deleted list $name`, parses the reply lines and
 * only proceeds when a line carries the exact requested name
 * together with the acting account id. It then runs
 * `.character deleted restore #guid` with the guid from that
 * same line: a name needle upstream is a LIKE substring match
 * that would restore every matching deleted character,
 * including other accounts', while a guid needle selects
 * exactly one row. A missing name and someone else's deleted
 * character get the identical generic refusal, and no restore
 * command is built in either case.
 *
 * Live reply format is UNVERIFIED against a running
 * worldserver in this environment. The expected console line
 * is the pinned upstream acore_string 1026 form
 * 'GUID: {} Name: {} Level: {} Account: {} ({}) Date: {}'
 * with the argument order (lowGuid, name, level, accountName,
 * accountId, deleteDate) of HandleCharacterDeletedListHelper
 * at commit 092e9ba6ff8dc6d861dddd1f31baa9d404381a85; the
 * pipe-delimited chat form of the same helper is also
 * accepted. This also needs CharDelete.Method = 1 upstream,
 * or deleted characters are removed outright and never
 * appear in the list.
 */
final class DeletedRestoreTool
{
    private const CONSOLE_LINE_PATTERN = '/GUID:\s*(\d+)\s+Name:\s*(\S+)\s+Level:\s*\d+\s+Account:\s*.*\((\d+)\)\s+Date:/';
    private const CHAT_LINE_PATTERN = '/\|\s*(\d+)\s*\|\s*(\S+)\s*\|\s*\d+\s*\|.*\((\d+)\)\s*\|/';

    public function __construct(
        private readonly SoapGateway $gateway,
    ) {
    }

    public function restore(int $actorAccountId, string $characterName): string
    {
        $reply = $this->gateway->deletedList($actorAccountId, $characterName);

        $deleted = self::findOwnDeletedCharacter($reply, $actorAccountId, $characterName);
        if ($deleted === null) {
            throw new ToolAccessException('Character not found for this account.');
        }

        return $this->gateway->deletedRestore($actorAccountId, $deleted['name'], $deleted['guid']);
    }

    /**
     * @return array{guid: int, name: string}|null
     */
    private static function findOwnDeletedCharacter(string $reply, int $actorAccountId, string $characterName): ?array
    {
        foreach (self::parseDeletedLines($reply) as $entry) {
            if (strcasecmp($entry['name'], $characterName) !== 0) {
                continue;
            }

            if ($entry['accountId'] !== $actorAccountId) {
                continue;
            }

            return ['guid' => $entry['guid'], 'name' => $entry['name']];
        }

        return null;
    }

    /**
     * @return list<array{guid: int, name: string, accountId: int}>
     */
    private static function parseDeletedLines(string $reply): array
    {
        $matches = [];
        $consoleCount = preg_match_all(self::CONSOLE_LINE_PATTERN, $reply, $matches);
        if ($consoleCount !== false && $consoleCount > 0) {
            return self::entriesFromMatches($matches);
        }

        $chatCount = preg_match_all(self::CHAT_LINE_PATTERN, $reply, $matches);
        if ($chatCount !== false && $chatCount > 0) {
            return self::entriesFromMatches($matches);
        }

        return [];
    }

    /**
     * @param array<int, mixed> $matches preg_match_all shape:
     *        index 0 is the whole match, then the capture groups
     *        in order: guid, name, account id.
     * @return list<array{guid: int, name: string, accountId: int}>
     */
    private static function entriesFromMatches(array $matches): array
    {
        $entries = [];
        foreach ((array) ($matches[1] ?? []) as $index => $guid) {
            $name = $matches[2][$index] ?? null;
            $accountId = $matches[3][$index] ?? null;
            if (!is_string($guid) || !is_string($name) || !is_string($accountId)) {
                continue;
            }

            $entries[] = [
                'guid' => (int) $guid,
                'name' => $name,
                'accountId' => (int) $accountId,
            ];
        }

        return $entries;
    }
}
