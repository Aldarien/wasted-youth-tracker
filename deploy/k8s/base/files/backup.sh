#!/bin/sh
# Runs inside the mysql:8.0 image. Password comes from MYSQL_PWD (a Podman secret).
set -eu

: "${DB_HOST:?}" "${DB_NAME:?}" "${DB_USER:?}"
KEEP_DAYS="${KEEP_DAYS:-14}"
stamp="$(date +%Y-%m-%d-%H%M)"
out="/backup/wyt-${stamp}.sql.gz"

mysqldump -h "$DB_HOST" -u "$DB_USER" --single-transaction --no-tablespaces "$DB_NAME" \
  | gzip > "${out}.part"
mv "${out}.part" "$out"

find /backup -name 'wyt-*.sql.gz' -mtime "+${KEEP_DAYS}" -delete
echo "backup written: $out"
