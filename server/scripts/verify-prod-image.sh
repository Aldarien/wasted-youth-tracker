#!/usr/bin/env bash
# Starts a disposable stack (MySQL, the production image run with the same hardening as
# deploy/quadlet and deploy/k8s, nginx-unprivileged) and probes it. Everything it creates
# is removed on exit. Usage: scripts/verify-prod-image.sh [image]   (default wyt-prod:verify)
set -euo pipefail
cd "$(dirname "$0")/../.."
export MSYS_NO_PATHCONV=1
IMG="${1:-wyt-prod:verify}"
S="${VERIFY_SUFFIX:-$$}"
NET="wytver-net-$S"; DB="wytver-db-$S"; PHP="wytver-php-$S"; WEB="wytver-web-$S"; VOL="wytver-public-$S"
PW="throwaway-$S"
HARDEN=(--read-only --tmpfs /tmp --cap-drop=ALL --security-opt no-new-privileges)

cleanup() {
  [ -z "${KEEP:-}" ] || return 0
  rm -f "${ENVF:-}" "${ENVF:-}.nopass"
  docker rm -f "$WEB" "$PHP" "$DB" >/dev/null 2>&1 || true
  docker network rm "$NET" >/dev/null 2>&1 || true
  docker volume rm "$VOL" >/dev/null 2>&1 || true
}
trap cleanup EXIT

# Environment: deploy/quadlet/wyt.env.example (DB_HOST changed to the throwaway DB container).
ENVF="$(mktemp)"; ENVF_ARG="$ENVF"; command -v cygpath >/dev/null 2>&1 && ENVF_ARG="$(cygpath -w "$ENVF")"
grep -vE '^\s*(#|$)' deploy/quadlet/wyt.env.example | sed "s/^DB_HOST=.*/DB_HOST=$DB/" > "$ENVF"
echo "DB_PASS=$PW" >> "$ENVF"
# TLS is terminated in front in production; here we probe over plain HTTP.
sed -i 's/^FORCE_HTTPS=.*/FORCE_HTTPS=false/' "$ENVF"
cat "$ENVF" | grep -v DB_PASS

docker network create "$NET" >/dev/null
docker volume create "$VOL" >/dev/null
docker run -d --name "$DB" --network "$NET" -e MYSQL_ROOT_PASSWORD="$PW" \
  -e MYSQL_DATABASE=wasted_youth_tracker -e MYSQL_USER=wyt -e MYSQL_PASSWORD="$PW" mysql:8.0 >/dev/null
echo "Waiting for MySQL..."
for _ in $(seq 1 60); do
  docker exec "$DB" mysql -uwyt -p"$PW" -h 127.0.0.1 -e 'SELECT 1' wasted_youth_tracker >/dev/null 2>&1 && ready=1 && break
  sleep 2
done
[ "${ready:-0}" = 1 ] || { echo "MySQL not ready" >&2; exit 1; }

echo "== migrate"
docker run --rm --name "wytver-migrate-$S" --network "$NET" --env-file "$ENVF_ARG" "${HARDEN[@]}" "$IMG" php bin/migrate.php

echo "== migrate again (idempotent), --check, prune job"
docker run --rm --network "$NET" --env-file "$ENVF_ARG" "${HARDEN[@]}" "$IMG" php bin/migrate.php
docker run --rm --network "$NET" --env-file "$ENVF_ARG" "${HARDEN[@]}" "$IMG" php bin/migrate.php --check
docker run --rm --network "$NET" --env-file "$ENVF_ARG" "${HARDEN[@]}" "$IMG" php bin/prune.php

echo "== DB_PASS_FILE instead of DB_PASS (secret mounted as a file)"
# mktemp makes the file 0600 and owned by the runner; the container user is a different uid, so
# make it world-readable like a Podman/Kubernetes secret mount (0444) would be.
SECF="$(mktemp)"; printf "%s\n" "$PW" > "$SECF"; chmod 644 "$SECF"; SECF_ARG="$SECF"; command -v cygpath >/dev/null 2>&1 && SECF_ARG="$(cygpath -w "$SECF")"
grep -v "^DB_PASS=" "$ENVF" > "$ENVF.nopass"; ENVNP_ARG="$ENVF.nopass"; command -v cygpath >/dev/null 2>&1 && ENVNP_ARG="$(cygpath -w "$ENVF.nopass")"
docker run --rm --network "$NET" --env-file "$ENVNP_ARG" -e DB_PASS_FILE=/run/secrets/db_pass -v "$SECF_ARG:/run/secrets/db_pass:ro" \
  "${HARDEN[@]}" "$IMG" php bin/migrate.php --check
rm -f "$SECF" "$ENVF.nopass"

echo "== read-only root without a /tmp tmpfs must fail with a clear message and exit 1"
if docker run --rm --network "$NET" --env-file "$ENVF_ARG" --read-only --cap-drop=ALL "$IMG" php bin/migrate.php; then
  echo "expected a failure" >&2; exit 1
fi

echo "== publish assets (like wyt-assets.container, run as the image user)"
docker run --rm "${HARDEN[@]}" -v "$VOL:/srv/public" "$IMG" sh -c 'cp -a /app/public/. /srv/public/'

echo "== start php-fpm"
docker run -d --name "$PHP" --network "$NET" --env-file "$ENVF_ARG" "${HARDEN[@]}" "$IMG" >/dev/null
sleep 3

echo "== start nginx"
docker run -d --name "$WEB" --network "$NET" "${HARDEN[@]}" --tmpfs /etc/nginx/conf.d:uid=101,gid=101 \
  -e PHP_UPSTREAM="$PHP:9000" -v "$VOL:/srv/public:ro" \
  -v "$PWD/deploy/nginx/default.conf.template:/etc/nginx/templates/default.conf.template:ro" \
  docker.io/nginxinc/nginx-unprivileged:1.27-alpine >/dev/null
sleep 6

probe() { printf "%s -> " "$1"; docker exec "$WEB" wget -S -O /dev/null "http://127.0.0.1:8080$1" 2>&1 | grep -m1 "HTTP/" || echo "no response"; }

for p in /health /ready / /assets/css/wasted.css /assets/js/index.js; do probe "$p"; done
echo "== nginx logs"; docker logs "$WEB" 2>&1 | tail -8
echo "== body of /health and /ready"
docker exec "$WEB" wget -qO- http://127.0.0.1:8080/health; echo
docker exec "$WEB" wget -qO- http://127.0.0.1:8080/ready; echo
echo "== php container stderr (last lines)"
docker logs "$PHP" 2>&1 | tail -15
echo "== php container: user and writes"
docker exec "$PHP" id -u
echo "== sessions stored in the database (SESSION_DRIVER=database is the image default)"
docker exec "$DB" mysql -uwyt -p"$PW" -N wasted_youth_tracker -e 'SELECT COUNT(*) AS sessions FROM sessions' 2>/dev/null
docker exec "$PHP" sh -c 'touch /app/x 2>&1 || echo "root fs read-only: ok"; ls /tmp/wyt/logs 2>&1 || true'
