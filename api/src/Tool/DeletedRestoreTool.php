<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tool;

/**
 * Restore a deleted character. Ownership is checked from the
 * deleted list output: exact name and account id on one line, or
 * the same refusal as a missing character. Restore by guid only.
 * A name match upstream is loose and can resurrect strangers.
 * Reply format is not verified live. See the parser below for
 * the expected shape. Needs CharDelete.Method = 1 upstream.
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
