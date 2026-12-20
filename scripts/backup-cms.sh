#!/usr/bin/env bash
# SPDX-License-Identifier: EUPL-1.2
# Copyright (c) 2026 Nadeshiko — Licensed under the EUPL.
#
# Dump the wow_cms database to backups/ with a SHA-256 manifest.
# Set AGE_RECIPIENT to encrypt the dump with age (recommended
# beyond throwaway local backups). DB_ROOT_PASSWORD is required.

set -euo pipefail
: "${DB_ROOT_PASSWORD:?Set DB_ROOT_PASSWORD in the environment.}"

cd "$(dirname "$0")/.."
mkdir -p backups

stamp="$(date +%Y%m%d-%H%M%S)"
target="backups/wow_cms-${stamp}.sql"
tmp="$(mktemp)"
trap 'rm -f "$tmp"' EXIT

# MYSQL_PWD inside the container: the password never enters the
# host argument list (visible via ps / docker top otherwise).
docker compose exec -T db sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mariadb-dump -uroot --single-transaction --routines --triggers wow_cms' > "$tmp"

if [ -n "${AGE_RECIPIENT:-}" ]; then
    command -v age >/dev/null 2>&1 || { echo "AGE_RECIPIENT is set but age is not installed." >&2; exit 1; }
    age -r "$AGE_RECIPIENT" -o "${target}.age" "$tmp"
    target="${target}.age"
else
    cp "$tmp" "$target"
    echo "Warning: unencrypted backup; set AGE_RECIPIENT for encrypted backups." >&2
fi

if command -v sha256sum >/dev/null 2>&1; then
    sha256sum "$target" > "${target}.sha256"
else
    shasum -a 256 "$target" > "${target}.sha256"
fi

printf '{"backup":"%s"}\n' "$target"
