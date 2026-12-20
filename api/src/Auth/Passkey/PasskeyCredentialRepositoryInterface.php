<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth\Passkey;

use DateTimeImmutable;

/**
 * Persistence for passkey_credentials rows.
 *
 * Implementations must use prepared statements and keep the
 * credential id and public key as raw bytes end to end.
 * Ownership is enforced in SQL: rename() and delete() carry
 * the account id in the WHERE clause, so a credential can
 * never be mutated through another account's id. create() is
 * a plain INSERT: registering a credential id that already
 * exists fails on the UNIQUE key instead of silently
 * reassigning the credential to a new account.
 */
interface PasskeyCredentialRepositoryInterface
{
    /**
     * Insert one credential and return its new row id.
     *
     * @param list<string> $transports Transports reported at registration; stored comma-separated, empty stores null.
     */
    public function create(
        int $accountId,
        string $credentialId,
        string $publicKeyCose,
        int $signCount,
        array $transports,
        ?string $name,
        DateTimeImmutable $createdAt,
    ): int;

    /**
     * Find a credential by its raw credential id bytes, or
     * null when no row matches. This is the sign-in lookup:
     * the assertion response names the credential, and the
     * account comes from this row, never from client input.
     */
    public function findByCredentialId(string $credentialId): ?PasskeyCredentialRecord;

    /**
     * List one account's credentials, newest first, capped at
     * 50 rows. Feeds the credential management page and the
     * excludeCredentials list of registration options.
     *
     * @return list<PasskeyCredentialRecord>
     */
    public function listForAccount(int $accountId): array;

    /**
     * Rename one credential, returning true only when this
     * account owns a row with that id and the label changed.
     */
    public function rename(int $id, int $accountId, string $name): bool;

    /**
     * Delete one credential owned by the account, returning
     * true only when a row was actually deleted.
     */
    public function delete(int $id, int $accountId): bool;

    /**
     * Record a verified assertion: store the counter value
     * the library validated and stamp last_used_at. The
     * caller passes the validated counter; the library has
     * already rejected any value that does not exceed the
     * previously stored one.
     */
    public function touchSignCount(string $credentialId, int $signCount, DateTimeImmutable $now): void;
}
