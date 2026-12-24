-- SPDX-License-Identifier: EUPL-1.2
-- Copyright (c) 2026 Nadeshiko -- Licensed under the EUPL.

-- The bot seed looks rows up by source when it retires entries a
-- source no longer contributes, so source gets its own index.
-- IF NOT EXISTS keeps the file re-runnable.

CREATE INDEX IF NOT EXISTS idx_bot_excluded_accounts_source
    ON bot_excluded_accounts (source);

CREATE INDEX IF NOT EXISTS idx_bot_excluded_characters_source
    ON bot_excluded_characters (source);
