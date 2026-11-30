# Sourced by backup.sh / restore.sh. Resolves DB_* from the environment, falling
# back to server/.env for any variable that is not already set. Never echoes values.
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
ENV_FILE="${ENV_FILE:-$ROOT/.env}"

read_env_file() {
  local key="$1" line
  [ -f "$ENV_FILE" ] || return 0
  line="$(grep -E "^${key}=" "$ENV_FILE" | tail -n1 || true)"
  line="${line#*=}"
  line="${line%$'\r'}"
  line="${line#\"}"; line="${line%\"}"
  line="${line#\'}"; line="${line%\'}"
  printf '%s' "$line"
}

for key in DB_HOST DB_PORT DB_NAME DB_USER DB_PASS; do
  if [ -z "${!key:-}" ]; then
    export "$key=$(read_env_file "$key")"
  fi
done
: "${DB_HOST:=localhost}"
: "${DB_PORT:=3306}"
for key in DB_NAME DB_USER; do
  [ -n "${!key:-}" ] || { echo "$key is not set (environment or $ENV_FILE)" >&2; exit 2; }
done
# Passed to the MySQL clients through the environment so it never appears in argv or output.
export MYSQL_PWD="${DB_PASS:-}"
