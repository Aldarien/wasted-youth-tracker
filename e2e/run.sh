#!/usr/bin/env bash
# End-to-end "walking skeleton" (milestone M2): the Rust client library talks over real HTTP to
# the production server image, everything disposable, on Linux or Git Bash with Docker.
# See docs/e2e.md. Usage: e2e/run.sh            (KEEP=1 leaves the containers for debugging)
set -euo pipefail
cd "$(dirname "$0")/.."
export MSYS_NO_PATHCONV=1

S="${E2E_SUFFIX:-$$-$RANDOM}"
NET="wyte2e-net-$S"; DB="wyte2e-db-$S"; PHP="wyte2e-php-$S"; WEB="wyte2e-web-$S"
VOL_CLIENT="wyte2e-client-$S"; VOL_PUBLIC="wyte2e-public-$S"; VOL_TARGET="wyte2e-target-$S"; VOL_DATA="wyte2e-data-$S"
IMG="wyte2e-prod:$S"
PW="throwaway-$S"
RUST_IMAGE="${RUST_IMAGE:-rust:1}"
HARDEN=(--read-only --tmpfs /tmp --cap-drop=ALL --security-opt no-new-privileges)
HOST_PWD="$(pwd -W 2>/dev/null || pwd)"
JAR="$(mktemp)"; ENVF="$(mktemp)"
PASS=0; FAIL=0

cleanup() {
  rc=$?
  if [ -n "${KEEP:-}" ]; then echo "KEEP set: leaving $WEB (network $NET)"; return; fi
  rm -f "$JAR" "$ENVF"
  docker rm -f "$WEB" "$PHP" "$DB" >/dev/null 2>&1 || true
  docker network rm "$NET" >/dev/null 2>&1 || true
  docker volume rm "$VOL_CLIENT" "$VOL_PUBLIC" "$VOL_TARGET" "$VOL_DATA" >/dev/null 2>&1 || true
  docker image rm "$IMG" >/dev/null 2>&1 || true
  exit $rc
}
trap cleanup EXIT

step() { printf '\n== %s\n' "$*"; }
check() { # check "description" command...   (command succeeds => pass)
  local d="$1"; shift
  if "$@" >/dev/null 2>&1; then PASS=$((PASS+1)); echo "  PASS  $d"; else FAIL=$((FAIL+1)); echo "  FAIL  $d"; fi
}
has() { grep -qF -- "$2" <<<"$1"; } # here-string: a pipe to grep -q can SIGPIPE the writer under pipefail
sql() { docker exec -i -e MYSQL_PWD="$PW" "$DB" mysql -N -B -uwyt wasted_youth_tracker -e "$1"; }

# --- host path of ENVF for docker --env-file (Git Bash needs a Windows path)
ENVF_ARG="$ENVF"; command -v cygpath >/dev/null 2>&1 && ENVF_ARG="$(cygpath -w "$ENVF")"

step "build the production server image and the devclient"
docker build -q --target production -t "$IMG" server >/dev/null
docker volume create "$VOL_TARGET" >/dev/null
CARGO_CACHE=()
[ -z "${E2E_CARGO_CACHE:-}" ] || CARGO_CACHE=(-v "$E2E_CARGO_CACHE:/usr/local/cargo/registry")
docker run --rm "${CARGO_CACHE[@]}" -v "$HOST_PWD:/w:ro" -v "$VOL_TARGET:/t" -e CARGO_TARGET_DIR=/t \
  -w /w/client-rs "$RUST_IMAGE" cargo build -p wyt-devclient --locked --quiet
echo "built"

step "start MySQL, migrate, publish assets, start php-fpm and nginx (same hardening as deploy/)"
# Environment: deploy/quadlet/wyt.env.example with DB_HOST pointing at the throwaway database.
grep -vE '^\s*(#|$)' deploy/quadlet/wyt.env.example | sed "s/^DB_HOST=.*/DB_HOST=$DB/" > "$ENVF"
echo "DB_PASS=$PW" >> "$ENVF"
echo "CLIENT_MSI_DIR=/srv/client" >> "$ENVF"   # P-new: installer download from the app
sed -i 's/^FORCE_HTTPS=.*/FORCE_HTTPS=false/' "$ENVF"   # TLS is terminated in front in production
sed -i 's/^AUTH_MODE=.*/AUTH_MODE=proxy/' "$ENVF"   # the example says session; this script drives the web UI without a login

docker network create "$NET" >/dev/null
docker volume create "$VOL_PUBLIC" >/dev/null
docker volume create "$VOL_DATA" >/dev/null
docker run -d --name "$DB" --network "$NET" -e MYSQL_ROOT_PASSWORD="$PW" \
  -e MYSQL_DATABASE=wasted_youth_tracker -e MYSQL_USER=wyt -e MYSQL_PASSWORD="$PW" mysql:8.0 >/dev/null
ready=0
for _ in $(seq 1 60); do
  if sql 'SELECT 1' >/dev/null 2>&1; then ready=1; break; fi
  sleep 2
done
[ "$ready" = 1 ] || { echo "MySQL not ready" >&2; exit 1; }

docker run --rm --network "$NET" --env-file "$ENVF_ARG" "${HARDEN[@]}" "$IMG" php bin/migrate.php
docker run --rm "${HARDEN[@]}" -v "$VOL_PUBLIC:/srv/public" "$IMG" sh -c 'cp -a /app/public/. /srv/public/'
docker volume create "$VOL_CLIENT" >/dev/null
MSI_BYTES="fake-msi-for-e2e-$S"
docker run --rm --user 0 "${HARDEN[@]}" -v "$VOL_CLIENT:/c" "$IMG" sh -c "printf %s \"$MSI_BYTES\" > /c/wasted-youth-tracker-9.9.9.msi; printf old > /c/wasted-youth-tracker-1.0.0.msi; chmod 644 /c/*.msi"
docker run -d --name "$PHP" --network "$NET" --env-file "$ENVF_ARG" "${HARDEN[@]}" -v "$VOL_CLIENT:/srv/client:ro" "$IMG" >/dev/null
docker run -d --name "$WEB" --network "$NET" "${HARDEN[@]}" --tmpfs /etc/nginx/conf.d:uid=101,gid=101 \
  -e PHP_UPSTREAM="$PHP:9000" -v "$VOL_PUBLIC:/srv/public:ro" \
  -v "$HOST_PWD/deploy/nginx/default.conf.template:/etc/nginx/templates/default.conf.template:ro" \
  -p 127.0.0.1::8080 docker.io/nginxinc/nginx-unprivileged:1.27-alpine >/dev/null
PORT="$(docker port "$WEB" 8080/tcp | head -1 | sed 's/.*://')"
BASE="http://127.0.0.1:$PORT"
SERVER_IN_NET="http://$WEB:8080"
ready=0
for _ in $(seq 1 30); do
  if [ "$(curl -s -o /dev/null -w '%{http_code}' "$BASE/ready" || true)" = 200 ]; then ready=1; break; fi
  sleep 2
done
[ "$ready" = 1 ] || { echo "server not ready"; docker logs "$PHP" 2>&1 | tail -20; exit 1; }
echo "server up at $BASE (devclient reaches it as $SERVER_IN_NET)"

# --- web UI helpers (AUTH_MODE=proxy: no login; CSRF token and session cookie are scraped)
csrf() { curl -s -c "$JAR" -b "$JAR" "$BASE/" | sed -n 's/.*name="_csrf" value="\([^"]*\)".*/\1/p' | head -1 || true; }
ui_post() { # ui_post path field=value ...   -> prints response body, HTTP status on last line
  local path="$1"; shift
  local tok; tok="$(csrf)"
  local args=(--data-urlencode "_csrf=$tok")
  for kv in "$@"; do args+=(--data-urlencode "$kv"); done
  curl -s -c "$JAR" -b "$JAR" -w '\n%{http_code}' "${args[@]}" "$BASE$path"
}
ui_ok() { local out; out="$(ui_post "$@")"; local code; code="$(printf '%s' "$out" | tail -1)"
  case "$code" in 200|303) ;; *) echo "UI POST $1 failed ($code)"; printf '%s\n' "$out" | head -5; exit 1;; esac
  printf '%s' "$out"; }
dcd() { # dcd DIR args...: devclient inside the network, data in a throwaway volume
  local dir="$1"; shift
  docker run --rm --network "$NET" -v "$VOL_TARGET:/t:ro" -v "$VOL_DATA:/data" "$RUST_IMAGE" \
    /t/debug/wyt-devclient "$@" --data-dir "/data/$dir"
}
dc() { dcd main "$@"; }
dc_rc() { dc "$@" 2>&1 || true; }
new_device() { # new_device name -> prints "deviceId token"
  local out; out="$(ui_ok /devices deviceName="$1" userId=e2e)"
  printf '%s %s\n' "$(sql "SELECT MAX(id) FROM devices")" \
    "$(printf '%s' "$out" | sed -n 's/.*id="enrollment-token"[^>]*>\([^<]*\)<.*/\1/p' | head -1)"
}

step "parent sets up a child, an app group with a rule and a limit (web UI)"
ui_ok / addUser=1 userId=e2e >/dev/null
TOTAL_LIMIT="$(sql "SELECT total_limit_id FROM users WHERE id='e2e'")"
ui_ok / addClass=1 className=Games >/dev/null
CLASS_ID="$(sql "SELECT id FROM classes WHERE name='Games'")"
ui_ok / addClassification=1 classId="$CLASS_ID" priority=10 regex=Minecraft >/dev/null
ui_ok / addLimit=1 userId=e2e limitName=Games >/dev/null
GAMES_LIMIT="$(sql "SELECT id FROM limits WHERE user='e2e' AND name='Games'")"
ui_ok / addMapping=1 classId="$CLASS_ID" limitId="$GAMES_LIMIT" >/dev/null
ui_ok / setLimitConfig=1 userId=e2e limitId="$TOTAL_LIMIT" configKey=minutes_day configValue=120 >/dev/null
ui_ok / setLimitConfig=1 userId=e2e limitId="$GAMES_LIMIT" configKey=minutes_day configValue=60 >/dev/null
check "child, class, rule and limit exist" test -n "$TOTAL_LIMIT" -a -n "$CLASS_ID" -a -n "$GAMES_LIMIT"

step "parent adds a device and reads the one-time enrollment token"
read -r DEV_ID TOKEN < <(new_device "E2E-PC")
check "token shown once on the device-added page" test -n "$TOKEN"
check "device is pending (no key yet)" test "$(sql "SELECT public_key IS NULL FROM devices WHERE id=$DEV_ID")" = 1

step "enroll"
OUT="$(dc_rc enroll --server "$SERVER_IN_NET" --token "$TOKEN")"; echo "$OUT"
check "enroll succeeds with the device id from the UI" has "$OUT" "\"device_id\":$DEV_ID"
check "server stored the public key and enrollment time" test "$(sql "SELECT public_key IS NOT NULL AND enrolled_at IS NOT NULL FROM devices WHERE id=$DEV_ID")" = 1
check "token burned" test "$(sql "SELECT COUNT(*) FROM enrollment_tokens WHERE used_at IS NOT NULL")" = 1

step "negative: reused enrollment token is rejected"
OUT="$(docker run --rm --network "$NET" -v "$VOL_TARGET:/t:ro" -v "$VOL_DATA:/data" "$RUST_IMAGE" \
  /t/debug/wyt-devclient enroll --server "$SERVER_IN_NET" --token "$TOKEN" --data-dir /data/reuse 2>&1 || true)"
echo "$OUT"
check "reused token -> 403 token_invalid" has "$OUT" '"code":"token_invalid"'
check "reused token -> status 403" has "$OUT" '"status":403'

step "negative: expired enrollment token is rejected"
read -r EXP_ID EXP_TOKEN < <(new_device "EXPIRED-PC")
sql "UPDATE enrollment_tokens SET expires_at = UNIX_TIMESTAMP() - 10 WHERE device_id=$EXP_ID"
OUT="$(docker run --rm --network "$NET" -v "$VOL_TARGET:/t:ro" -v "$VOL_DATA:/data" "$RUST_IMAGE" \
  /t/debug/wyt-devclient enroll --server "$SERVER_IN_NET" --token "$EXP_TOKEN" --data-dir /data/expired 2>&1 || true)"
echo "$OUT"
check "expired token -> 403 token_expired" has "$OUT" '"code":"token_expired"'

step "run 3 ticks: game title with a browser URL, an unclassified title, an ignored process"
REPORT="$(dc run --ticks 3)"; echo "$REPORT"
check "every /v1/rx answered 200" test "$(printf '%s' "$REPORT" | grep -o '"path":"/v1/rx","status":200' | wc -l)" -ge 3
check "config fetched (200) and account mapped" has "$REPORT" '"account_status":"mapped"'
check "game window reported with its browser hostname" has "$REPORT" '"hostname":"games.example.org"'
check "ignored process (explorer.exe) never reported" test "$(printf '%s' "$REPORT" | grep -c 'File Explorer')" = 0
check "Games limit has budget left (60 min day budget)" grep -qE '"name":"Games","next_slot":null,"remaining_seconds":[1-9]' <<<"$REPORT"
check "game window counts against the Games limit" has "$REPORT" "\"limit_ids\":[$TOTAL_LIMIT,$GAMES_LIMIT]"
check "no close action while the budget is not exhausted" test "$(printf '%s' "$REPORT" | grep -c '"kind":"close"')" = 0
GAME_TITLE='Minecraft Wiki https://games.example.org/minecraft - Mozilla Firefox'
check "activity row: game title, hostname, child e2e, class Games" test \
  "$(sql "SELECT COUNT(*) FROM activity a JOIN classes c ON c.id=a.class_id WHERE a.user='e2e' AND a.title='$GAME_TITLE' AND a.hostname='games.example.org' AND c.name='Games'")" -ge 1
check "activity row: unclassified title for e2e without hostname" test \
  "$(sql "SELECT COUNT(*) FROM activity WHERE user='e2e' AND title='Quarterly Report - Notepad' AND hostname IS NULL")" -ge 1
check "no activity row for the ignored process" test "$(sql "SELECT COUNT(*) FROM activity WHERE title='File Explorer'")" = 0
check "device last seen updated" test "$(sql "SELECT last_seen_at >= UNIX_TIMESTAMP() - 120 FROM devices WHERE id=$DEV_ID")" = 1
DASH="$(curl -s "$BASE/")"
check "dashboard shows the game title and the child" has "$DASH" 'Minecraft Wiki https://games.example.org/minecraft'
check "dashboard shows the Games group usage" has "$DASH" 'Games'
check "dashboard lists the device" has "$DASH" 'E2E-PC'
CFG="$(dc_rc probe config)"; echo "$CFG"
check "/v1/config answers 200 with settings" has "$CFG" '"sample_interval_seconds"'

step "offline: stop the server, run 2 ticks, restart; the queued activity arrives once, in order"
# One recorded sample = one new `seq` for the child (rows of consecutive samples are merged into one interval).
NOTE_SQL="SELECT COALESCE(MAX(seq),0) FROM activity WHERE user='e2e'"
BATCH_SQL="SELECT COUNT(*) FROM rx_batches"
ROWS_BEFORE="$(sql "$NOTE_SQL")"; BATCHES_BEFORE="$(sql "$BATCH_SQL")"
docker stop "$WEB" >/dev/null
OFF="$(dc_rc run --ticks 2)"; echo "$OFF"
check "server down: /v1/rx gets no HTTP answer" has "$OFF" '"path":"/v1/rx","status":null'
check "the 2 samples are queued locally" has "$OFF" '"queued_samples":2'
check "enforced from the cache while offline: nothing closed (time is left)" test "$(printf '%s' "$OFF" | grep -c '"kind":"close"')" = 0
check "nothing recorded on the server while it was down (sequence unchanged)" test "$(sql "$NOTE_SQL")" = "$ROWS_BEFORE"
docker run --rm -v "$VOL_DATA:/data" "$RUST_IMAGE" cp /data/main/queue.bin /data/main/queue.lost-response
docker start "$WEB" >/dev/null
PORT="$(docker port "$WEB" 8080/tcp | head -1 | sed 's/.*://')"; BASE="http://127.0.0.1:$PORT"
ready=0
for _ in $(seq 1 30); do
  if [ "$(curl -s -o /dev/null -w '%{http_code}' "$BASE/ready" || true)" = 200 ]; then ready=1; break; fi
  sleep 2
done
[ "$ready" = 1 ] || { echo "server did not come back"; exit 1; }
BACK="$(dc_rc run --ticks 1)"; echo "$BACK"
check "queued samples were sent as batches (idempotency keys, 200)" test "$(printf '%s' "$BACK" | grep -o '"idempotency_key":"[0-9a-f]\{32\}"' | sort -u | wc -l)" -ge 2
check "no batch was a duplicate on the first flush" test "$(printf '%s' "$BACK" | grep -c '"duplicate":true')" = 0
check "queue is empty after the flush" has "$BACK" '"queued_samples":0'
check "activity arrived exactly once: 2 queued samples + 1 live sample recorded" test "$(sql "$NOTE_SQL")" = "$((ROWS_BEFORE + 3))"
check "the server recorded one row per batch key" test "$(sql "$BATCH_SQL")" = "$((BATCHES_BEFORE + 2))"
# Simulate a lost response: restore the queue file as it was before the flush, so the first batch is sent again with its saved key.
docker run --rm -v "$VOL_DATA:/data" "$RUST_IMAGE" cp /data/main/queue.lost-response /data/main/queue.bin
AGAIN="$(dc_rc run --ticks 1)"; echo "$AGAIN"
check "a replayed batch key is answered as duplicate and records nothing" has "$AGAIN" '"accepted":0,"duplicate":true'

step "negative: tampered, replayed, stale and unsigned requests"
OUT="$(dc_rc probe tampered)"; echo "$OUT"
check "tampered body -> 401 bad_signature" has "$OUT" '"code":"bad_signature"'
OUT="$(dc_rc probe replay)"; echo "$OUT"
check "replay: first accepted (200)" has "$OUT" '"responses":[{"body":{'
check "replay: second -> 401 nonce_replayed" has "$OUT" '"code":"nonce_replayed"'
OUT="$(dc_rc probe stale)"; echo "$OUT"
check "stale timestamp -> 401 timestamp_out_of_window" has "$OUT" '"code":"timestamp_out_of_window"'
OUT="$(dc_rc probe unsigned)"; echo "$OUT"
check "unsigned request -> 401 signature_missing" has "$OUT" '"code":"signature_missing"'

step "several Windows accounts on one PC at once: mapped, unassigned then assigned, untracked (P3-13)"
# One device, three accounts logged on together (devclient session n+1 = account n). SIDs sort as
# KID < GUEST < PARENT, so the kid reports first and is the one the "device added with a child"
# rule maps; the other two start unassigned.
SID_KID='S-1-5-21-9-9-9-2001'; SID_GUEST='S-1-5-21-9-9-9-2002'; SID_PARENT='S-1-5-21-9-9-9-2003'
MC_KID='Minecraft Wiki https://games.example.org/minecraft - Mozilla Firefox'
MC_GUEST='Minecraft Server - Mozilla Firefox'
cat > "$ENVF.script" <<JSON
{"accounts":[
 {"sid":"$SID_KID","name":"kid","ticks":[{"windows":[{"title":"$MC_KID","process":"firefox.exe"}]}]},
 {"sid":"$SID_GUEST","name":"guest","ticks":[{"windows":[{"title":"$MC_GUEST","process":"firefox.exe"}]}]},
 {"sid":"$SID_PARENT","name":"parent","ticks":[{"windows":[{"title":"Parent Notes - Notepad","process":"notepad.exe"}]}]}
]}
JSON
docker run --rm -i -v "$VOL_DATA:/data" "$RUST_IMAGE" sh -c 'cat > /data/multi.json' < "$ENVF.script"; rm -f "$ENVF.script"
read -r MULTI_ID MULTI_TOKEN < <(new_device "MULTI-PC")
dcd multi enroll --server "$SERVER_IN_NET" --token "$MULTI_TOKEN" >/dev/null
dcm() { dcd multi run --script /data/multi.json "$@"; }
ui_ok / addUser=1 userId=e2e2 >/dev/null
TOTAL2="$(sql "SELECT total_limit_id FROM users WHERE id='e2e2'")"
ui_ok / setLimitConfig=1 userId=e2e2 limitId="$TOTAL2" configKey=minutes_day configValue=120 >/dev/null

REPORT="$(dcm --ticks 3)"; echo "$REPORT"
check "the three accounts are tracked together" has "$REPORT" "\"tracked\":[\"$SID_KID\",\"$SID_GUEST\",\"$SID_PARENT\"]"
check "one rx per account per tick (3 accounts x 3 ticks)" test "$(printf '%s' "$REPORT" | grep -o '"path":"/v1/rx","status":200' | wc -l)" = 9
check "the account verified by the client is the one in each rx" test "$(printf '%s' "$REPORT" | grep -o "\"account_sid\":\"$SID_GUEST\"" | wc -l)" -ge 3
check "first account is mapped to the child (device added with a child)" test "$(sql "SELECT user_id FROM device_accounts WHERE device_id=$MULTI_ID AND windows_sid='$SID_KID'")" = e2e
check "second account is unassigned" test "$(sql "SELECT mode FROM device_accounts WHERE device_id=$MULTI_ID AND windows_sid='$SID_GUEST'")" = unassigned
check "third account is unassigned" test "$(sql "SELECT mode FROM device_accounts WHERE device_id=$MULTI_ID AND windows_sid='$SID_PARENT'")" = unassigned
check "the server created the rows with the names the helpers reported" test "$(sql "SELECT GROUP_CONCAT(windows_name ORDER BY windows_name) FROM device_accounts WHERE device_id=$MULTI_ID")" = guest,kid,parent
check "config of an unassigned account carries the default allowance" has "$REPORT" '"default_limit":{"daily_seconds":1800}'
check "the default allowance is not used up yet: nothing closed" test "$(printf '%s' "$REPORT" | grep -c '"kind":"close"')" = 0
check "only the mapped child's activity is recorded" test "$(sql "SELECT COUNT(*) FROM activity WHERE title='$MC_GUEST' OR title='Parent Notes - Notepad'")" = 0
check "the kid's window is recorded for the kid" test "$(sql "SELECT COUNT(*) FROM activity WHERE user='e2e' AND title='$MC_KID'")" -ge 1
DASH="$(curl -s "$BASE/")"
check "dashboard card 'Unassigned accounts' asks the parent about the guest" has "$DASH" 'Unassigned accounts'
check "the card names both unassigned accounts" test "$(printf '%s' "$DASH" | grep -c '<strong>guest</strong>\|<strong>parent</strong>')" = 2
check "the card does not list the mapped account" test "$(printf '%s' "$DASH" | grep -c '<strong>kid</strong>')" = 0

echo "-- the parent marks the parent account untracked and sets the allowance to 0 minutes"
PARENT_ACC="$(sql "SELECT id FROM device_accounts WHERE device_id=$MULTI_ID AND windows_sid='$SID_PARENT'")"
GUEST_ACC="$(sql "SELECT id FROM device_accounts WHERE device_id=$MULTI_ID AND windows_sid='$SID_GUEST'")"
ui_ok / untrackAccount=1 accountId="$PARENT_ACC" >/dev/null
ui_ok / setGlobalConfig=1 configKey=unassigned_daily_minutes configValue=0 >/dev/null
REPORT="$(dcm --ticks 6)"; echo "$REPORT"
check "untracked account is reported exactly once per client start, never closed" test "$(printf '%s' "$REPORT" | grep -o "\"account_sid\":\"$SID_PARENT\"" | wc -l)" = 1
check "untracked: its window is never closed" test "$(printf '%s' "$REPORT" | grep -c '"kind":"close","title":"Parent Notes')" = 0
check "unassigned with a 0 minute allowance: the guest's window is closed" has "$REPORT" "\"kind\":\"close\",\"title\":\"$MC_GUEST\""
check "the guest got its own time-up announcement" has "$REPORT" "\"actions_by_account\":{\"$SID_GUEST\""
check "the kid (mapped, time left) is not closed" test "$(printf '%s' "$REPORT" | grep -c "\"kind\":\"close\",\"title\":\"Minecraft Wiki")" = 0
check "still nothing recorded for the guest or the parent" test "$(sql "SELECT COUNT(*) FROM activity WHERE title='$MC_GUEST' OR title='Parent Notes - Notepad'")" = 0
check "the untracked account left the dashboard card, the guest stays" test "$(curl -s "$BASE/" | grep -c '<strong>parent</strong>')" = 0

echo "-- the parent assigns the guest to the second child; accounts never share limits"
ui_ok / assignAccount=1 accountId="$GUEST_ACC" userId=e2e2 >/dev/null
ui_ok / setLimitConfig=1 userId=e2e limitId="$GAMES_LIMIT" configKey=minutes_day configValue=0 >/dev/null
REPORT="$(dcm --ticks 6)"; echo "$REPORT"
check "the guest is mapped now and its activity is recorded for the second child" test "$(sql "SELECT COUNT(*) FROM activity WHERE user='e2e2' AND title='$MC_GUEST'")" -ge 1
check "nothing of the guest was recorded for the first child" test "$(sql "SELECT COUNT(*) FROM activity WHERE user='e2e' AND title='$MC_GUEST'")" = 0
check "the first child's Games limit is used up: the kid's window is closed" has "$REPORT" "\"kind\":\"close\",\"title\":\"$MC_KID\""
check "the second child's window of the same group is not closed (separate limit)" test "$(printf '%s' "$REPORT" | grep -c "\"kind\":\"close\",\"title\":\"$MC_GUEST\"")" = 0
check "the untracked account is still not closed" test "$(printf '%s' "$REPORT" | grep -c '"kind":"close","title":"Parent Notes')" = 0
ui_ok / setLimitConfig=1 userId=e2e limitId="$GAMES_LIMIT" configKey=minutes_day configValue=60 >/dev/null
ui_ok / clearGlobalConfig=1 configKey=unassigned_daily_minutes >/dev/null

step "limit of 0 minutes for Games: the client must emit the close action for the game only"
ui_ok / setLimitConfig=1 userId=e2e limitId="$GAMES_LIMIT" configKey=minutes_day configValue=0 >/dev/null
REPORT="$(dc run --ticks 6)"; echo "$REPORT"
check "server reports Games with no time left" grep -qE '"name":"Games","next_slot":null,"remaining_seconds":(0|-[0-9]+)' <<<"$REPORT"
check "client announces the doomed window (time up)" has "$REPORT" '"kind":"ask_close"'
check "client emits close for the game window" has "$REPORT" '"kind":"close","title":"Minecraft Wiki https://games.example.org/minecraft - Mozilla Firefox"'
check "the unclassified window is not closed" test "$(printf '%s' "$REPORT" | grep -c '"kind":"close","title":"Quarterly Report')" = 0

step "negative: revoked device is rejected"
ui_ok / revokeDevice=1 deviceId="$DEV_ID" >/dev/null
OUT="$(dc_rc probe config)"; echo "$OUT"
check "revoked device -> 401 device_revoked on /v1/config" has "$OUT" '"code":"device_revoked"'
REPORT="$(dc run --ticks 1)"; echo "$REPORT"
check "revoked device -> rx rejected with device_revoked" has "$REPORT" '"code":"device_revoked"'

step "parent-only uninstall: the parent issues a code, the client redeems it (P3-12.6)"
issue_code() { # issue_code deviceId -> prints the one-time uninstall code
  ui_ok "/devices/$1/uninstall-code" | sed -n 's/.*id="uninstall-code"[^>]*>\([^<]*\)<.*/\1/p' | head -1
}
read -r UN_ID UN_TOKEN < <(new_device "UNINSTALL-PC")
dcd uninstall enroll --server "$SERVER_IN_NET" --token "$UN_TOKEN" >/dev/null
UN_CODE="$(issue_code "$UN_ID")"
check "the parent UI shows a code of the documented shape" test -n "$(printf '%s' "$UN_CODE" | grep -E '^[A-HJKMNP-Z2-9]{5}-[A-HJKMNP-Z2-9]{5}$')"
check "only a 64 character hash of the code is stored" test "$(sql "SELECT LENGTH(code_hash) FROM uninstall_codes WHERE device_id=$UN_ID")" = 64
OUT="$(dcd uninstall uninstall --code AAAAA-AAAAA 2>&1 || true)"; echo "$OUT"
check "wrong code -> 403 uninstall_code_invalid" has "$OUT" '"code":"uninstall_code_invalid"'
check "wrong code leaves the device active" test "$(sql "SELECT revoked_at IS NULL FROM devices WHERE id=$UN_ID")" = 1
OUT="$(dcd uninstall uninstall --code "$UN_CODE" 2>&1 || true)"; echo "$OUT"
check "right code is accepted" has "$OUT" '"outcome":"authorized"'
check "the device is revoked by the server" test "$(sql "SELECT revoked_at IS NOT NULL FROM devices WHERE id=$UN_ID")" = 1
check "the code is burned" test "$(sql "SELECT used_at IS NOT NULL FROM uninstall_codes WHERE device_id=$UN_ID")" = 1
check "the client deleted its key and settings" test -z "$(docker run --rm -v "$VOL_DATA:/data" "$RUST_IMAGE" ls /data/uninstall | grep -E 'device.key|service.toml' || true)"
check "the UI lists it as uninstalled" has "$(curl -s "$BASE/")" 'uninstalled'
check "the uninstall was audited without the code" test "$(sql "SELECT COUNT(*) FROM audit_log WHERE action='DeviceUninstalled'")" = 1
check "the code is not in the audit log" test "$(sql "SELECT COUNT(*) FROM audit_log WHERE detail LIKE '%${UN_CODE//-/}%' OR detail LIKE '%$UN_CODE%'")" = 0
read -r EX_ID EX_TOKEN < <(new_device "UNINSTALL-EXPIRED-PC")
dcd uninstall-expired enroll --server "$SERVER_IN_NET" --token "$EX_TOKEN" >/dev/null
EX_CODE="$(issue_code "$EX_ID")"
sql "UPDATE uninstall_codes SET expires_at = UNIX_TIMESTAMP() - 10 WHERE device_id=$EX_ID"
OUT="$(dcd uninstall-expired uninstall --code "$EX_CODE" 2>&1 || true)"; echo "$OUT"
check "expired code -> 403 uninstall_code_expired" has "$OUT" '"code":"uninstall_code_expired"'
check "an expired code keeps the device and its key" test "$(sql "SELECT revoked_at IS NULL FROM devices WHERE id=$EX_ID")" = 1

step "download the Windows client from the app (CLIENT_MSI_DIR, read-only mount)"
# AUTH_MODE=proxy here, so there is no parent login to test: the session gate is covered by
# server/tests/Integration/ClientDownloadTest.php. This checks the real image, mount and nginx path.
MSI_HDR="$(curl -s -D - -o /dev/null "$BASE/downloads/windows-client" || true)"
check "the newest installer (9.9.9, not 1.0.0) is served with 200" has "$MSI_HDR" ' 200'
check "served as an attachment named after the file" has "$MSI_HDR" 'filename="wasted-youth-tracker-9.9.9.msi"'
check "Content-Type is application/octet-stream" has "$(tr 'A-Z' 'a-z' <<<"$MSI_HDR")" 'content-type: application/octet-stream'
check "the bytes are exactly the file" test "$(curl -s "$BASE/downloads/windows-client")" = "$MSI_BYTES"
check "the devices tab shows its sha256" has "$(curl -s "$BASE/")" "$(printf %s "$MSI_BYTES" | sha256sum | cut -d' ' -f1)"
check "a file name in the path reaches nothing" test "$(curl -s -o /dev/null -w '%{http_code}' "$BASE/downloads/windows-client/wasted-youth-tracker-1.0.0.msi")" != 200

step "result"
echo "passed: $PASS, failed: $FAIL"
[ "$FAIL" = 0 ] || { echo "E2E FAILED"; docker logs "$PHP" 2>&1 | tail -30; exit 1; }
echo "E2E OK"
