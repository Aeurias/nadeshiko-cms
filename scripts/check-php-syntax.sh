#!/usr/bin/env bash
# SPDX-License-Identifier: EUPL-1.2
# Syntax-check staged PHP files inside the app container.
# Skips quietly when the stack is not running, so plain commits stay possible;
# CI runs the full PHPStan/PHPUnit suites regardless.
set -u

# Git Bash on Windows rewrites /app/... arguments into Windows paths
# before handing them to docker.exe; disable that conversion.
export MSYS_NO_PATHCONV=1

if ! docker compose exec -T app true >/dev/null 2>&1; then
    echo "Skipping PHP syntax check: app container is not running."
    exit 0
fi

fail=0
for file in "$@"; do
    [ -f "$file" ] || continue
    case "$file" in
        api/*) container_path="/app/${file#api/}" ;;
        *) echo "Skipping path outside api/: $file"; continue ;;
    esac
    if ! docker compose exec -T app php -l "$container_path" >/dev/null 2>&1; then
        echo "PHP syntax error: $file"
        fail=1
    fi
done
exit "$fail"
