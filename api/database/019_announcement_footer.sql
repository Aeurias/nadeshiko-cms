-- SPDX-License-Identifier: EUPL-1.2
-- Copyright (c) 2026 Nadeshiko -- Licensed under the EUPL.

-- Optional closing line under an announcement body, such as an
-- author credit or a pointer to more information. NULL means none.

ALTER TABLE announcements
    ADD COLUMN footer VARCHAR(200) NULL
        COMMENT 'Optional line under the body, rendered after it'
        AFTER body;
