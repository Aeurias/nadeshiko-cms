-- Copyright (c) 2026 Nadeshiko
-- Licensed under the EUPL.
-- SPDX-License-Identifier: EUPL-1.2
--
-- Linked OAuth identities for the wow_cms database. Run this
-- against wow_cms only, after 005_security_events.sql (and
-- after 006, 007 and 008 when those migrations are present).
--
-- One row links one provider account (provider plus the
-- provider's stable user id) to one game account. Rows are
-- created only by link-by-intent: a signed-in user links a
-- provider while authenticated. Sign-in by a provider never
-- creates a row and never links by email address, so an
-- unknown provider identity simply cannot sign in.
--
-- account_id is a plain copy of acore_auth.account.id with
-- deliberately no foreign key: that table lives in a separate
-- database. email is the provider-reported address captured
-- at link time, kept for display and support only; it is
-- never used to match or create an account. No provider
-- access token, refresh token or client secret is stored.
--
-- The UNIQUE key on (provider, provider_user_id) is the
-- upsert target for linkAccount(); the account_id index
-- serves unlink-by-account and the future credential list.
-- CREATE TABLE IF NOT EXISTS makes re-running this file a
-- no-op.

CREATE TABLE IF NOT EXISTS oauth_identities (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    provider VARCHAR(32) NOT NULL COMMENT 'Provider name, e.g. google',
    provider_user_id VARCHAR(255) NOT NULL COMMENT 'Stable user id at the provider (Google sub)',
    account_id INT UNSIGNED NOT NULL COMMENT 'Plain copy of acore_auth.account.id; no FK across databases',
    email VARCHAR(254) NULL COMMENT 'Provider-reported email at link time; never used for matching',
    created_at DATETIME NOT NULL,
    last_login_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_oauth_provider_user (provider, provider_user_id),
    KEY idx_oauth_account (account_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
