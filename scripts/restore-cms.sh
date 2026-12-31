#!/usr/bin/env bash
# SPDX-License-Identifier: EUPL-1.2
# Copyright (c) 2026 Nadeshiko — Licensed under the EUPL.
#
# Restore a backup-cms.sh dump into a target database.
#
# Usage: scripts/restore-cms.sh <backup-file> <target-database> [--confirm-production]
#
# The target wow_cms itself requires --confirm-production.
# Encrypted .age backups need AGE_IDENTITY_FILE (age identity
# file path) in the environment.

set -euo pipefail
: "${DB_ROOT_PASSWORD:?Set DB_ROOT_PASSWORD in the environment.}"

if [ "$#" -lt 2 ] || [ "$#" -gt 3 ]; then
    echo "Usage: scripts/restore-cms.sh <backup-file> <target-database> [--confirm-production]" >&2
    exit 2
fi

source_file="$1"
target_db="$2"
confirm_production="${3:-}"

if [[ ! "$target_db" =~ ^[a-z0-9_]+$ ]]; then
    echo "Target database name is invalid." >&2
    exit 2
fi

if [ "$target_db" = "wow_cms" ] && [ "$confirm_production" != "--confirm-production" ]; then
    echo "Refusing to restore over wow_cms without --confirm-production." >&2
    exit 2
fi

if [ ! -f "$source_file" ]; then
    echo "Backup file not found: $source_file" >&2
    exit 2
fi

# Canonicalise before changing directory: a relative path must keep
# resolving to the file the operator named, after the cd below.
source_file="$(cd "$(dirname "$source_file")" && pwd)/$(basename "$source_file")"

if [ ! -f "${source_file}.sha256" ]; then
    echo "Missing checksum manifest: ${source_file}.sha256" >&2
    exit 1
fi

# The manifest records the path from the repo root (backups/x.sql), so
# verify the digest against the named file instead of trusting that path.
expected="$(cut -d ' ' -f 1 "${source_file}.sha256")"
if command -v sha256sum >/dev/null 2>&1; then
    computed="$(sha256sum "$source_file")"
else
    computed="$(shasum -a 256 "$source_file")"
fi
[ "$expected" = "${computed%% *}" ] \
    || { echo "Backup checksum verification failed; refusing to restore." >&2; exit 1; }

if [ -n "${AGE_IDENTITY_FILE:-}" ] && [ -f "$AGE_IDENTITY_FILE" ]; then
    AGE_IDENTITY_FILE="$(cd "$(dirname "$AGE_IDENTITY_FILE")" && pwd)/$(basename "$AGE_IDENTITY_FILE")"
fi

cd "$(dirname "$0")/.."

plain_file="$source_file"
tmp=""
trap '[ -n "$tmp" ] && rm -f "$tmp"' EXIT

case "$source_file" in
    *.age)
        command -v age >/dev/null 2>&1 || { echo "age is not installed." >&2; exit 1; }
        : "${AGE_IDENTITY_FILE:?AGE_IDENTITY_FILE is required for encrypted backups.}"
        tmp="$(mktemp)"
        age -d -i "$AGE_IDENTITY_FILE" -o "$tmp" "$source_file"
        plain_file="$tmp"
        ;;
esac

# MYSQL_PWD inside the container: no password in the host argv.
# The database name is a positional argument, so the query can
# read it as $1 inside the container's shell.
count_tables() {
    docker compose exec -T db sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mariadb -uroot -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '\''$1'\'';"' _ "$target_db"
}

docker compose exec -T db sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mariadb -uroot -e "CREATE DATABASE IF NOT EXISTS \`'"$target_db"'\`;"'

echo "tables before: $(count_tables)"
docker compose exec -T db sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mariadb -uroot "$1"' _ "$target_db" < "$plain_file"
echo "tables after: $(count_tables)"
