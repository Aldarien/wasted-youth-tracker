#!/usr/bin/env bash
# Restores a dump produced by backup.sh into the configured database.
# Usage: bin/restore.sh <backup.sql[.gz]> [--yes]
# DESTRUCTIVE: tables in the dump replace existing tables of the same name.
# Reads DB_* from the environment or server/.env. Point it at a disposable
# database when drilling; see docs/operations.md.
set -euo pipefail
. "$(dirname "${BASH_SOURCE[0]}")/_db-env.sh"

FILE="${1:-}"
[ -n "$FILE" ] && [ -f "$FILE" ] || { echo "Usage: $0 <backup.sql[.gz]> [--yes]" >&2; exit 2; }

if [ "${2:-}" != "--yes" ]; then
  printf 'Restore %s into database "%s" on %s? Existing tables will be replaced. [y/N] ' \
    "$FILE" "$DB_NAME" "$DB_HOST" >&2
  read -r answer
  [ "$answer" = "y" ] || { echo "Aborted." >&2; exit 1; }
fi

if [[ "$FILE" == *.gz ]]; then
  gzip -dc "$FILE"
else
  cat "$FILE"
fi | mysql -h "$DB_HOST" -P "$DB_PORT" -u "$DB_USER" "$DB_NAME"

echo "Restore complete into $DB_NAME."
