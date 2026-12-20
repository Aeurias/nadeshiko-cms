#!/usr/bin/env bash
# Copyright (c) 2026 Nadeshiko
# Licensed under the EUPL.
# SPDX-License-Identifier: EUPL-1.2
#
# Fail the commit when a staged PHP file lacks the EUPL SPDX header.
# Twig, CSS and shell headers are checked by check-file-headers.py.
set -u

fail=0
for file in "$@"; do
    case "$file" in
        *.php) ;;
        *) continue ;;
    esac
    [ -f "$file" ] || continue
    if ! head -20 "$file" | grep -q 'SPDX-License-Identifier: EUPL-1.2'; then
        echo "Missing EUPL header: $file"
        fail=1
    fi
done

if [ "$fail" -ne 0 ]; then
    echo "Every PHP file must start with the EUPL header block (see AGENTS.md)."
    exit 1
fi
exit 0
