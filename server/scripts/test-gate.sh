#!/usr/bin/env bash
# Runs PHPStan and PHPUnit against a disposable MySQL container.
# Never touches the dev database: it starts its own DB on a private network
# and removes everything on exit.
set -euo pipefail

cd "$(dirname "$0")/.."
SUFFIX="${GATE_SUFFIX:-$$}"
NET="wytgate-net-$SUFFIX"
DB="wytgate-db-$SUFFIX"
IMG="wytgate-php:local"

cleanup() {
  docker rm -f "$DB" >/dev/null 2>&1 || true
  docker network rm "$NET" >/dev/null 2>&1 || true
}
trap cleanup EXIT

# On Git Bash for Windows, pass native paths and stop MSYS rewriting /app.
if command -v cygpath >/dev/null 2>&1; then
  export MSYS_NO_PATHCONV=1
  SRC="$(pwd -W)"
  DOCS="$(cd ../docs && pwd -W)"
else
  SRC="$(pwd)"
  DOCS="$(cd ../docs && pwd)"
fi

docker build -q --target dev -t "$IMG" . >/dev/null
docker network create "$NET" >/dev/null
docker run -d --name "$DB" --network "$NET" \
  -e MYSQL_ROOT_PASSWORD=root -e MYSQL_DATABASE=wasted_test \
  mysql:8.0 >/dev/null

echo "Waiting for the test database..."
for _ in $(seq 1 60); do
  if docker exec "$DB" mysql -uroot -proot -h 127.0.0.1 -e 'SELECT 1' wasted_test >/dev/null 2>&1; then
    ready=1; break
  fi
  sleep 2
done
[ "${ready:-0}" = 1 ] || { echo "Test database did not become ready" >&2; exit 1; }

docker run --rm --network "$NET" \
  -e DB_HOST="$DB" -e DB_NAME=wasted_test -e DB_USER=root -e DB_PASS=root \
  -v "$SRC:/app" -v "$DOCS:/docs:ro" -w /app "$IMG" \
  sh -c 'vendor/bin/phpstan analyse --no-progress && vendor/bin/phpunit'
