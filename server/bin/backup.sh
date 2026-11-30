#!/usr/bin/env bash
# Dumps the application database to a timestamped, gzip-compressed file.
# Usage: bin/backup.sh [output-dir]   (default: ./backups, or $BACKUP_DIR)
# Reads DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS from the environment or server/.env.
set -euo pipefail
. "$(dirname "${BASH_SOURCE[0]}")/_db-env.sh"

OUT_DIR="${1:-${BACKUP_DIR:-$ROOT/backups}}"
mkdir -p "$OUT_DIR"
FILE="$OUT_DIR/${DB_NAME}-$(date -u +%Y%m%dT%H%M%SZ).sql.gz"

trap 'rm -f "$FILE"' ERR
mysqldump -h "$DB_HOST" -P "$DB_PORT" -u "$DB_USER" \
  --single-transaction --routines --triggers --no-tablespaces \
  "$DB_NAME" | gzip -9 > "$FILE"
trap - ERR

echo "Backup written: $FILE"
