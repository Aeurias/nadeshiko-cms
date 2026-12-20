<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Characters;

/**
 * Read-only lists behind the return-mail and restore-item tools.
 *
 * Both lists are scoped to one character guid; the caller must
 * have proved that the character belongs to the signed-in account
 * first. Nothing here writes.
 */
interface MailboxRepositoryInterface
{
    /**
     * Delivered, unexpired, normal mail the character can still
     * return: player mail not yet marked returned. Newest first.
     *
     * @return list<MailboxMail>
     */
    public function listMail(int $characterGuid): array;

    /**
     * The character's recoverable items, newest first.
     *
     * @return list<RecoveryItem>
     */
    public function listRecoveryItems(int $characterGuid): array;
}
