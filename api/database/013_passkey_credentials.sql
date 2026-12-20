-- Copyright (c) 2026 Nadeshiko
-- Licensed under the EUPL.
-- SPDX-License-Identifier: EUPL-1.2
--
-- Stored WebAuthn credentials (passkeys) for the wow_cms
-- database. Run this against wow_cms only. The file is
-- independent of every other migration: passkey_challenges
-- (014) is applied alongside it by the passkey wiring.
--
-- One row is one registered authenticator credential for one
-- game account. credential_id is the raw credential id bytes
-- returned by the authenticator at registration; it is unique
-- across all accounts because an authenticator credential must
-- never be claimable by two accounts. public_key_cose holds
-- the COSE-encoded credential public key exactly as attested,
-- so a database leak exposes public keys only, never anything
-- that can sign. sign_count is the authenticator signature
-- counter cloned from the last verified ceremony; an assertion
-- whose counter does not exceed the stored value is rejected
-- by the library counter check before this column is updated.
--
-- account_id is a plain copy of acore_auth.account.id with
-- deliberately no foreign key: that table lives in a separate
-- database, matching oauth_identities. transports is the
-- comma-separated client-reported transport list captured at
-- registration (usb, nfc, ble, smart-card, hybrid, internal),
-- kept for credential descriptors and display only; it is
-- never trusted for a security decision. name is the
-- user-chosen credential label shown on the management page.
-- last_used_at stays null until the first successful
-- passkey sign-in.
--
-- CREATE TABLE IF NOT EXISTS makes re-running this file
-- a no-op.

CREATE TABLE IF NOT EXISTS passkey_credentials (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    account_id INT UNSIGNED NOT NULL COMMENT 'Plain copy of acore_auth.account.id; no FK across databases',
    credential_id VARBINARY(255) NOT NULL COMMENT 'Raw WebAuthn credential id bytes',
    public_key_cose MEDIUMBLOB NOT NULL COMMENT 'COSE-encoded credential public key',
    sign_count BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Last verified authenticator signature counter',
    transports VARCHAR(255) NULL COMMENT 'Comma-separated transports reported at registration',
    name VARCHAR(64) NULL COMMENT 'User-chosen credential label',
    created_at DATETIME NOT NULL,
    last_used_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_passkey_credential_id (credential_id),
    KEY idx_passkey_account (account_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
