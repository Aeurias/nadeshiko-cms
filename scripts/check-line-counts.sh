#!/usr/bin/env bash
# Copyright (c) 2026 Nadeshiko
# Licensed under the EUPL.
# SPDX-License-Identifier: EUPL-1.2
#
# Check PHP file lengths.
#
# Hard limits fail the check:
# - api/src PHP files: 300 lines
# - api/tests PHP files: 500 lines
#
# Targets only warn:
# - api/src PHP files: 250 lines
# - api/tests PHP files: 400 lines
#
# Usage: check-line-counts.sh [--src-only] [file ...]
# With --src-only, the tests tree is skipped. CI uses this flag:
# the tests tree still holds oversized files.
# With file arguments, only those files are checked, so the
# Lefthook hook gates new work on the files a commit touches
# while the full-tree debt stays visible in CI. In that mode a
# hard-limit breach is a FAIL only when it is new (the file was
# within the limit at HEAD); a file already over the limit is a
# WARN naming it as existing debt on the split queue, so fixes
# to an oversized file are not blocked by its pre-existing size.
set -u

src_only=0
explicit_files=()
for arg in "$@"; do
    case "$arg" in
        --src-only)
            src_only=1
            ;;
        -h|--help)
            echo "Usage: $0 [--src-only]"
            exit 0
            ;;
        --*)
            echo "Unknown argument: $arg" >&2
            echo "Usage: $0 [--src-only] [file ...]" >&2
            exit 2
            ;;
        *)
            explicit_files+=("$arg")
            ;;
    esac
done

repo_root="$(cd "$(dirname "${BASH_SOURCE[0]:-$0}")/.." && pwd)"
fail=0

# $1 is the directory, $2 the hard limit, $3 the target, $4 the label.
check_tree() {
    local dir="$1"
    local hard_limit="$2"
    local target="$3"
    local label="$4"
    [ -d "$dir" ] || return 0

    local file lines relative
    while IFS= read -r -d '' file; do
        lines="$(wc -l < "$file" | tr -d '[:space:]')"
        relative="${file#"$repo_root"/}"
        if [ "$lines" -gt "$hard_limit" ]; then
            echo "FAIL ($label hard limit $hard_limit): $relative ($lines lines)"
            fail=1
        elif [ "$lines" -gt "$target" ]; then
            echo "WARN ($label target $target): $relative ($lines lines)"
        fi
    done < <(find "$dir" -type f -name '*.php' -print0 | sort -z)
}

check_file() {
    local file="$1"
    local lines head_lines hard_limit target label relative
    relative="${file#"$repo_root"/}"
    lines="$(wc -l < "$file" | tr -d '[:space:]')"
    case "$relative" in
        api/src/*) hard_limit=300; target=250; label="src" ;;
        api/tests/*)
            [ "$src_only" -eq 0 ] || return 0
            hard_limit=500; target=400; label="tests"
            ;;
        *) return 0 ;;
    esac
    head_lines="$(git -C "$repo_root" show "HEAD:$relative" 2>/dev/null | wc -l | tr -d '[:space:]')"
    head_lines="${head_lines:-0}"
    if [ "$lines" -gt "$hard_limit" ] && [ "$head_lines" -le "$hard_limit" ]; then
        echo "FAIL ($label hard limit $hard_limit): $relative ($lines lines, new breach)"
        fail=1
    elif [ "$lines" -gt "$hard_limit" ]; then
        echo "WARN ($label hard limit $hard_limit, existing debt on the split queue): $relative ($lines lines)"
    elif [ "$lines" -gt "$target" ]; then
        echo "WARN ($label target $target): $relative ($lines lines)"
    fi
}

if [ "${#explicit_files[@]}" -gt 0 ]; then
    for file in "${explicit_files[@]}"; do
        [ -f "$file" ] && check_file "$file"
    done
else
    check_tree "$repo_root/api/src" 300 250 "src"

    if [ "$src_only" -eq 0 ]; then
        check_tree "$repo_root/api/tests" 500 400 "tests"
    fi
fi

if [ "$fail" -ne 0 ]; then
    echo "One or more PHP files exceed the hard line limit. Split the file or extract a helper."
    exit 1
fi
exit 0
