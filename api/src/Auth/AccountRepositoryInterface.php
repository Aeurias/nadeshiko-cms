<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth;

/**
 * Game account credential access against acore_auth.account.
 *
 * Implementations must
 * use prepared statements and bind salt and verifier as raw binary
 * (PDO::PARAM_LOB); hex or base64 text must never be bound into the
 * binary(32) columns. No plaintext password or password hash ever
 * reaches this interface: registration and password change hand over a
 * fresh salt plus verifier from Srp6Verifier instead.
 */
interface AccountRepositoryInterface
{
    /**
     * Find one account by its canonical username: the stored display
     * name uppercased with the ASCII-only rule in Srp6Verifier. The
     * caller canonicalises; implementations look the name up as given.
     */
    public function findByUsername(string $canonicalUsername): ?GameAccountRecord;

    /**
     * Find one account by its id, for callers that already hold the
     * id from a live session and must not trust a posted username.
     */
    public function findById(int $accountId): ?GameAccountRecord;

    /**
     * Partial username search for administrator player lookup.
     * Implementations match part of the stored username
     * case-insensitively with LIKE wildcards escaped, ordered by
     * username, capped at $limit rows (1 to 50).
     *
     * @return list<GameAccountRecord>
     */
    public function searchByUsername(string $partial, int $limit = 20): array;

    /**
     * Create one account for the canonical username and return its
     * new id. Salt and verifier are raw 32-byte strings from
     * Srp6Verifier, bound as binary by implementations.
     */
    public function createAccount(string $username, string $salt, string $verifier): int;

    /**
     * Replace salt and verifier after a password change or reset.
     * Both values are raw 32-byte strings from Srp6Verifier.
     */
    public function saveVerifier(int $accountId, string $salt, string $verifier): void;

    /**
     * Rotate salt and verifier only when they still match the
     * expected current values (compare-and-swap). Returns false
     * without writing when a concurrent change already rotated
     * them, so password-change and reset flows cannot interleave.
     */
    public function saveVerifierIfUnchanged(
        int $accountId,
        string $expectedSalt,
        string $expectedVerifier,
        string $salt,
        string $verifier,
    ): bool;

    /**
     * Store the account email address for verification and recovery
     * mail. Column-scoped: implementations update only the email
     * column. The caller validates the address format.
     */
    public function saveEmail(int $accountId, string $email): void;
}
