<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth\OAuth;

use DateTimeImmutable;

/**
 * Linked OAuth identity persistence in wow_cms.
 *
 * Rows are created only by linkAccount(), which the handler
 * calls only while the account owner holds a valid session:
 * linking is by intent, never by a matching email address.
 * Sign-in looks a row up with findByProvider() and creates
 * nothing. No provider token is ever stored here.
 *
 * linkAccount() upserts on the (provider, providerUserId)
 * unique key but never moves a row to another account: a
 * re-link from a different account is refused, not reassigned.
 * When the caller is the owning account it replaces the stored
 * email only with a supplied one, so a null email never erases
 * the address captured earlier.
 */
interface OAuthIdentityRepositoryInterface
{
    public function findByProvider(string $provider, string $providerUserId): ?OAuthIdentityRecord;

    /**
     * Find the identity linked for one provider and account, or
     * null when nothing is linked. Used by the unlink flow,
     * which knows the provider and account but not the
     * provider-side user id.
     */
    public function findForAccount(string $provider, int $accountId): ?OAuthIdentityRecord;

    /**
     * List every identity linked to one account, ordered by
     * provider, for account data export.
     *
     * @return list<OAuthIdentityRecord>
     */
    public function listForAccount(int $accountId): array;

    public function linkAccount(
        string $provider,
        string $providerUserId,
        int $accountId,
        ?string $email,
    ): OAuthIdentityRecord;

    public function touchLogin(string $provider, string $providerUserId, DateTimeImmutable $at): void;

    public function deleteForAccount(string $provider, int $accountId): void;
}
