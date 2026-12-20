<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tool;

use DateTimeImmutable;

/**
 * Tool run persistence for the tool_audit table.
 *
 * One row per SOAP tool run, success or failure. Implementations
 * must use prepared statements and store only the fields named
 * here: never command text, subjects, bodies or credentials.
 * The caller supplies the timestamp from its own clock; the
 * gateway passes its injected clock reading. Nullable strings
 * are trimmed, empty becomes null, invalid UTF-8 becomes null,
 * and values are capped at their column lengths in code points.
 */
interface ToolAuditRepositoryInterface
{
    /**
     * Record one tool run and return its new row id.
     *
     * tool is the gateway template key; itemId is the tool's
     * numeric subject id (item entry, recovery-item id or mail
     * id, by tool) or null when the tool has none.
     */
    public function record(
        int $actorAccountId,
        string $tool,
        ?string $characterName,
        ?int $itemId,
        bool $success,
        ?string $errorClass,
        DateTimeImmutable $createdAt,
    ): int;

    /**
     * List one actor's tool runs, newest first, for the player
     * tool history page.
     *
     * The limit must be between 1 and 200 inclusive; anything
     * else raises InvalidArgumentException.
     *
     * @return list<ToolAuditRecord>
     */
    public function listForActor(int $actorId, int $limit = 50): array;

    /**
     * Anonymize retained audit rows for one actor (recorded-
     * account erasure): actor becomes 0 and the character name
     * is cleared. Returns rows anonymized.
     */
    public function anonymizeForActor(int $actorId): int;
}
