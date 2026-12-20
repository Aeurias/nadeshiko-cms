-- Copyright (c) 2026 Nadeshiko
-- Licensed under the EUPL.
-- SPDX-License-Identifier: EUPL-1.2
--
-- Single-use WebAuthn ceremony challenges for the wow_cms
-- database. Run this against wow_cms only.
--
-- Every registration or authentication ceremony issued by
-- PasskeyService stores one random challenge here before the
-- options reach the browser. Finishing a ceremony consumes
-- the row: the matching row is deleted in the same step that
-- proves it was presented, so a challenge can never be
-- replayed. Expired rows are deleted by the next consume
-- attempt for that challenge, and deleteExpired() sweeps the
-- rest opportunistically.
--
-- purpose is 'registration' or 'authentication' and is part
-- of every consume lookup, so a challenge minted for one
-- ceremony can never finish the other. account_id carries the
-- account for registration challenges. Authentication
-- challenges are issued before sign-in for the discoverable
-- (usernameless) flow, when the account is not known yet, so
-- account_id is null there and the account is resolved from
-- the verified credential instead.
--
-- The challenge bytes themselves are stored, not a hash:
-- unlike a session token the challenge is not a bearer secret
-- (it travels to the browser in plaintext options and comes
-- back inside clientDataJSON), and its only value is being
-- unguessable before issuance and single-use afterwards.
--
-- CREATE TABLE IF NOT EXISTS makes re-running this file
-- a no-op.

CREATE TABLE IF NOT EXISTS passkey_challenges (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    account_id INT UNSIGNED NULL COMMENT 'Registration account; null for pre-login authentication challenges',
    purpose VARCHAR(16) NOT NULL COMMENT 'registration or authentication',
    challenge VARBINARY(255) NOT NULL COMMENT 'Raw random challenge bytes (32 bytes issued)',
    expires_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_passkey_challenges_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
