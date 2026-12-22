#!/usr/bin/env bash
# Copyright (c) 2026 Nadeshiko
# Licensed under the EUPL.
# SPDX-License-Identifier: EUPL-1.2
#
# Block files that must never be pushed: local database dumps,
# environment files and oversized files. Push rulesets are not
# available on personal repositories, so this check plus the CI
# job in lint.yml is the equivalent guard.
#
# Usage: check-blocked-paths.sh [--tracked] [file ...]
# With --tracked, every tracked file is checked. With file
# arguments, only those files are checked, so the Lefthook hook
# gates a commit on its staged files.

set -u

max_bytes=$((2 * 1024 * 1024))
blocked=0

if [ "${1:-}" = "--tracked" ]; then
    shift
    mapfile -d '' -t files < <(git ls-files -z)
else
    files=("$@")
fi

for path in "${files[@]}"; do
    [ -f "$path" ] || continue
    reason=
    case "$path" in
        dumps/* | */dumps/*) reason='database dump directory' ;;
        *.sql.gz | *.dump | *.sqlite | *.sqlite3) reason='local database file' ;;
        .env | */.env | .env.* | */.env.*)
            case "$path" in
                *.env.example) ;;
                *) reason='environment file' ;;
            esac
            ;;
    esac
    if [ -z "$reason" ]; then
        case "$path" in
            # The armory's DBC exports are large plain-text game tables
            # that ship with the engine on purpose (see docs/armory-3d.md).
            # Only the known exports are exempt; any other file under that
            # directory still has to pass the size cap.
            api/resources/armory/dbc/Achievement_3.3.5_12340.csv | \
                api/resources/armory/dbc/AchievementCategory_3.3.5_12340.csv | \
                api/resources/armory/dbc/GlyphProperties_3.3.5_12340.csv | \
                api/resources/armory/dbc/ItemDisplayInfo_3.3.5_12340.csv | \
                api/resources/armory/dbc/Item_3.3.5_12340.csv | \
                api/resources/armory/dbc/SpellIcon_3.3.5_12340.csv | \
                api/resources/armory/dbc/Spell_armory.csv | \
                api/resources/armory/dbc/TalentTab_3.3.5_12340.csv | \
                api/resources/armory/dbc/Talent_3.3.5_12340.csv) ;;
            *)
                size=$(wc -c < "$path")
                if [ "$size" -gt "$max_bytes" ]; then
                    reason="file larger than 2 MB ($size bytes)"
                fi
                ;;
        esac
    fi
    if [ -n "$reason" ]; then
        printf 'blocked: %s (%s)\n' "$path" "$reason" >&2
        blocked=1
    fi
done

if [ "$blocked" -ne 0 ]; then
    echo 'Remove or relocate the files above; see .gitignore.' >&2
    exit 1
fi
