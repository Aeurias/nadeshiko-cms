<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Status;

use JsonException;

/**
 * Reads and writes the JSON shape of a status cache entry.
 *
 * An entry is exactly two keys: `stored_at` (epoch seconds) and
 * `payload` (the four-key status payload). Anything else is a miss.
 * Decoding never throws: corrupt JSON and the wrong shape both return
 * null, so a damaged cache file can only ever cause a recompute.
 */
final class StatusCacheEntryCodec
{
    /**
     * @return null|array{payload: array{auth_up: bool, world_up: bool, online_count: ?int, checked_at: string}, stored_at: int}
     */
    public function entryFromContents(string $contents): ?array
    {
        $decoded = $this->decode($contents);
        if ($decoded === null) {
            return null;
        }

        return $this->entry($decoded);
    }

    /**
     * @return null|array{auth_up: bool, world_up: bool, online_count: ?int, checked_at: string}
     */
    public function payloadFromContents(string $contents): ?array
    {
        return $this->entryFromContents($contents)['payload'] ?? null;
    }

    /**
     * @param array<array-key, mixed> $decoded
     * @return null|array{payload: array{auth_up: bool, world_up: bool, online_count: ?int, checked_at: string}, stored_at: int}
     */
    public function entry(array $decoded): ?array
    {
        if (!$this->hasExactKeys($decoded, ['stored_at', 'payload'])) {
            return null;
        }

        $storedAt = $decoded['stored_at'] ?? null;
        if (!is_int($storedAt)) {
            return null;
        }

        $payload = $decoded['payload'] ?? null;
        if (!is_array($payload)) {
            return null;
        }

        $validated = $this->payload($payload);
        if ($validated === null) {
            return null;
        }

        return ['stored_at' => $storedAt, 'payload' => $validated];
    }

    /**
     * @param array<array-key, mixed> $payload
     * @return null|array{auth_up: bool, world_up: bool, online_count: ?int, checked_at: string}
     */
    public function payload(array $payload): ?array
    {
        if (!$this->hasExactKeys($payload, ['auth_up', 'world_up', 'online_count', 'checked_at'])) {
            return null;
        }
        $authUp = $this->boolValue($payload, 'auth_up');
        $worldUp = $this->boolValue($payload, 'world_up');
        $onlineCount = $payload['online_count'] ?? null;
        $checkedAt = $this->nonEmptyStringValue($payload, 'checked_at');
        if ($authUp === null || $worldUp === null || $checkedAt === null || (!is_int($onlineCount) && $onlineCount !== null)) {
            return null;
        }

        return ['auth_up' => $authUp, 'world_up' => $worldUp, 'online_count' => $onlineCount, 'checked_at' => $checkedAt];
    }

    /**
     * @param array{auth_up: bool, world_up: bool, online_count: ?int, checked_at: string} $payload
     */
    public function encode(array $payload, int $storedAt): ?string
    {
        try {
            return json_encode(
                ['stored_at' => $storedAt, 'payload' => $payload],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            );
        } catch (JsonException) {
            return null;
        }
    }

    /**
     * @return null|array<array-key, mixed>
     */
    private function decode(string $contents): ?array
    {
        try {
            $decoded = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param array<array-key, mixed> $values
     * @param list<string> $keys
     */
    private function hasExactKeys(array $values, array $keys): bool
    {
        if (count($values) !== count($keys)) {
            return false;
        }
        foreach ($keys as $key) {
            if (!array_key_exists($key, $values)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    private function boolValue(array $payload, string $key): ?bool
    {
        $value = $payload[$key] ?? null;

        return is_bool($value) ? $value : null;
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    private function nonEmptyStringValue(array $payload, string $key): ?string
    {
        $value = $payload[$key] ?? null;
        if (!is_string($value) || $value === '') {
            return null;
        }

        return $value;
    }
}
