# Operations

## Backup

`server/bin/backup.sh [output-dir]` writes a gzip-compressed `mysqldump` named
`<DB_NAME>-<UTC timestamp>.sql.gz` (default directory `server/backups/`, or `$BACKUP_DIR`).
It uses `--single-transaction`, so it does not lock tables. Connection settings come from
`DB_HOST`, `DB_PORT` (default 3306), `DB_NAME`, `DB_USER`, `DB_PASS`, taken from the environment or
from `server/.env`. The password is handed to `mysqldump` through `MYSQL_PWD` and is never printed
or placed on a command line. A failed dump removes its partial file.

Requires the `mysqldump` and `mysql` clients on the host (or run the scripts in a container that has them).

Schedule example (daily at 02:30, keep 14 days):

```
30 2 * * * cd /srv/wyt/server && bin/backup.sh /srv/backups && find /srv/backups -name '*.sql.gz' -mtime +14 -delete
```

Copy backups off the host; a backup on the same disk is not a backup.

## Restore

`server/bin/restore.sh <backup.sql[.gz]> [--yes]` loads a dump into the database named by `DB_NAME`.
It asks for confirmation unless `--yes` is given. **Tables in the dump replace existing tables of
the same name**, so double-check `DB_HOST`/`DB_NAME` first.

Procedure for a real recovery:

1. Stop the app (or put it in maintenance) so no writes arrive during the restore.
2. Take a fresh backup of the current state, even if broken.
3. `bin/restore.sh /srv/backups/<file>.sql.gz`
4. Run `php bin/migrate.php` in case the dump predates the current schema.
5. Start the app and check the admin UI and a client heartbeat.

## Restore drill

Run the drill after any change to the backup scripts and at least once per release. It must only
ever target a disposable database. `server/scripts/restore-drill.sh` does everything below in one go:
it starts a throwaway `mysql:8.0` container on a private docker network, creates sample data,
backs up, drops the tables, restores, compares row counts, and removes the container, network and
volume on exit.

```bash
bash server/scripts/restore-drill.sh
```

### Last verified run (2026-11-30)

Run from the repository root in Git Bash on Windows with Docker Desktop. Steps the script executed
(client commands ran in `mysql:8.0` containers on the private network, with the repo's `server/`
mounted at `/app`):

1. `docker network create wytdrill-net-<pid>`; `docker run -d ... mysql:8.0` (database `wyt_drill`, root password only used inside this network).
2. Created `devices` (2 rows) and `activity` (3 rows).
3. `bash bin/backup.sh /bk` -> `Backup written: /bk/wyt_drill-20261130T233925Z.sql.gz`
4. `DROP TABLE devices, activity`; a count query failed with `ERROR 1146 Table 'wyt_drill.devices' doesn't exist`, as expected.
5. `bash bin/restore.sh /bk/<file> --yes` -> `Restore complete into wyt_drill.`
6. Row counts (devices, activity) before: `2 3`; after: `2 3`. **Match.**

## Production image

`server/Dockerfile` has a `dev` target (PHP only; code comes from the `.:/app` mount, used by
`docker-compose.yml` and `scripts/test-gate.sh`) and a `production` target (the default last
stage): `composer install --no-dev` and `npm ci && npm run build:assets` run in build stages;
the runtime stage is `php:8.4-fpm` with `pdo_mysql` and `mbstring`, the code, `vendor/` and
`public/` baked in, `USER 10001:10001`, php-fpm unprivileged on port 9000 logging to stderr, and
an empty `/srv/public` owned by 10001 (so a fresh asset volume is writable by the image user).

```sh
cd server
docker build --target production -t wyt-prod:verify .
docker run --rm wyt-prod:verify id -u                      # 10001
docker run --rm wyt-prod:verify sh -c 'php -l public/index.php && test -f vendor/autoload.php && test -f public/assets/css/wasted.css'
bash scripts/verify-prod-image.sh wyt-prod:verify          # disposable stack, removed on exit
```

`scripts/verify-prod-image.sh` creates a private network, a throwaway `mysql:8.0`, runs
`php bin/migrate.php`, copies `/app/public` into a volume (as `wyt-assets` does), starts the
image and `nginxinc/nginx-unprivileged:1.27-alpine` (rendering `deploy/nginx/default.conf.template`
with `PHP_UPSTREAM`), all with `--read-only --tmpfs /tmp --cap-drop=ALL --security-opt
no-new-privileges` and the settings of `deploy/quadlet/wyt.env.example` (`LOG_DIRECTORY=/tmp/logs`,
`FORCE_HTTPS` switched off for plain HTTP), then probes through nginx.

Verified on Docker 29.9 (2026-12-01): migration succeeded; `/health` 200 `{"status":"ok"}`,
`/ready` 200 `{"status":"ready"}`, `/` 200, `/assets/css/wasted.css` and `/assets/js/index.js` 200;
JSON request logs and php-fpm access/notice lines appear on `docker logs` (stderr); writing to
`/app` fails with "Read-only file system"; file logs land in the tmpfs `/tmp/logs`. The run found
one deploy bug, fixed: nginx (uid 101) could not render its template into a root-owned
`/etc/nginx/conf.d` tmpfs, so `wyt-web.container` now uses `Tmpfs=/etc/nginx/conf.d:mode=1777` (Docker accepts `uid=101,gid=101`, Podman 5 rejects it: `unknown mount option "uid=101"`).
That run also saw an unknown route answer 500; it now answers 404.

CI (`.github/workflows/docker-image.yml`) builds the production target on pull requests touching
`server/**` or `deploy/**`, runs the checks above and `verify-prod-image.sh`; on `v*` tags it then
publishes to GHCR.

## Container runtime: hardening, sessions, secrets, jobs

### Read-only root filesystem and writable paths

The application never writes under `/app`. Two things are written at runtime, both under the
system temp directory by default, so a `tmpfs` (Podman `Tmpfs=/tmp`) or `emptyDir` (Kubernetes)
mounted at `/tmp` is all that is needed:

| Setting | Default | Meaning |
|---------|---------|---------|
| `LOG_DIRECTORY` | `/tmp/wyt/logs` | rotating JSON file log; set it **empty** to disable the file log |
| `LOG_STDERR` | `true` (image: set) | JSON log lines on stderr (journald / `kubectl logs`); the real log |
| `TWIG_CACHE_DIR` | `/tmp/wyt/twig` | compiled templates; set it **empty** to disable the cache |

At start-up `StartupHealthCheck` checks every directory the process needs (the two above, plus the
PHP session directory when `SESSION_DRIVER=file`) and fails with a message naming the setting, the
path and the uid, for example `LOG_DIRECTORY (/tmp/wyt/logs) does not exist and cannot be created
as uid 10001. Mount a writable volume or tmpfs there ...`. Verified in Docker with
`--read-only` and no `/tmp` tmpfs (`scripts/verify-prod-image.sh`).

Recommended container hardening (used by `deploy/quadlet` and `deploy/k8s`): non-root UID 10001,
read-only root filesystem, `--cap-drop=ALL` (`DropCapability=ALL` / `capabilities.drop: [ALL]`),
`--security-opt no-new-privileges` (`NoNewPrivileges=true` / `allowPrivilegeEscalation: false`),
seccomp `RuntimeDefault`, and memory limits (php-fpm 256 MiB, nginx 128 MiB in the Kubernetes
manifests; `MemoryMax=` / `PodmanArgs=--memory` for Quadlet if you want a ceiling).

### Parent sessions (`SESSION_DRIVER`)

`file` (default for the dev flow) keeps PHP file sessions; `database` stores them in the
`sessions` table, so any replica can serve any request and a restart does not log parents out.
The production image sets `SESSION_DRIVER=database`. Sessions live 8 hours; expired rows are never
read and are deleted by PHP's own garbage collection and by `bin/prune.php`. Parent session
cookies are random ids; the table holds the session data only (parent id, CSRF token).

### Secrets: `*_FILE`

Any setting `NAME` also accepts `NAME_FILE=/path/to/file`; the file contents (trailing newline
removed) become the value. Setting both `NAME` and `NAME_FILE` is an error, an unreadable file
fails start-up with a message naming the variable and path. Only `DB_PASS` is secret today.

- **Podman**: `printf '%s' 'pw' | podman secret create wyt-db-password -`, then either
  `Secret=wyt-db-password,type=env,target=DB_PASS` (what the Quadlet units use) or a file mount
  `Secret=wyt-db-password,target=/run/secrets/db_pass` plus `Environment=DB_PASS_FILE=/run/secrets/db_pass`.
- **Kubernetes**: `kubectl create secret generic wyt-secrets --from-literal=DB_PASS=...`, then
  either `valueFrom.secretKeyRef` (what the manifests use) or mount the Secret as a volume at
  `/run/secrets/wyt` and set `DB_PASS_FILE=/run/secrets/wyt/DB_PASS`. Restart the pods after rotating
  the Secret either way (the value is read once per php-fpm request but pooled DB connections and
  running workers are not guaranteed to pick it up).
- Compose / Docker: `secrets:` mounts to `/run/secrets/<name>`; set `DB_PASS_FILE` to it.

### One-shot jobs

All jobs run the same image with the same environment as the app.

| Job | Command | Schedule (shipped units) |
|-----|---------|--------------------------|
| Migrate | `php bin/migrate.php` (idempotent; `--check` is read-only and exits 1 when the database is unreachable or tables are missing) | before the app starts (Quadlet `wyt-migrate`, Kubernetes init container) |
| Prune | `php bin/prune.php [--before=YYYY-MM-DD]` deletes expired sessions, then prunes activity and old log files older than the retention policy set in the admin UI (or `--before`); with no policy and no `--before` only sessions are deleted | daily 03:10 (`wyt-prune.timer`, `CronJob wyt-prune`) |
| Backup | `bin/backup.sh` in the `mysql:8.0` image | daily 03:30 (`wyt-backup.timer`, `CronJob wyt-backup`) |
| Weekly report | `php bin/send-weekly-report.php [--print]` emails the last 7 days (time per app group, top sites, per child) to `MAIL_TO` and/or sends a short per-child summary to ntfy (`NTFY_URL`); the job succeeds if at least one configured channel succeeds, exits 1 only when all of them fail, and with none configured logs one line and exits 0 (the report is at `/report`); `--print` writes the text version to stdout instead and needs no SMTP | Mondays 07:00 (`wyt-report.timer`, `CronJob wyt-weekly-report`) |
| Alerts | `php bin/evaluate-alerts.php` raises device-offline alerts and emails pending alerts as one digest (skipped when email is not configured) | every 10 minutes (`wyt-alerts.timer`, `CronJob wyt-alerts`) |

All of them exit non-zero with a one-line message on stderr on failure, and are safe to re-run.


### Weekly report and alerts (P4-1, P4-2)

Pages (same login as the admin UI): `/report` (last 7 days: time per app group and top sites per
child, overlapping windows counted once) and `/alerts` (open alerts, dismiss, and the rules).

**Email settings** (`server/.env.example`): email is on when `SMTP_HOST`, `MAIL_FROM` and `MAIL_TO`
(comma-separated) are all set. `SMTP_ENCRYPTION` is `starttls` (default, port 587), `tls` (port 465)
or `none` (port 25); certificates are verified. `SMTP_USERNAME` enables AUTH PLAIN;
`SMTP_PASSWORD` can be given as `SMTP_PASSWORD_FILE` (Podman/Kubernetes secret file). Without
these, `bin/send-weekly-report.php` logs "no notification channel configured, nothing sent" and exits 0 (unless ntfy is configured) and alerts stay
in the UI.

**ntfy push settings** (`server/.env.example`): push is on when `NTFY_URL` (the full topic URL, http or
https, no credentials in it) is set; it is independent of email. `NTFY_TOKEN` (or `NTFY_TOKEN_FILE`)
is an optional bearer token for a protected topic; `NTFY_USERNAME` + `NTFY_PASSWORD(_FILE)` give basic
auth instead (not together with a token). A token or credentials without `NTFY_URL` is a configuration
error. `NTFY_TIMEOUT_SECONDS` (default 10) and `NTFY_PRIORITY` (1-5, default 3; alerts have no
severity, so every alert uses it) are optional. `bin/evaluate-alerts.php` POSTs each new alert once
(title = alert type, body = the alert text, headers `Title`, `Priority`, `Tags`, `Authorization`) and
records it in `alerts.pushed_at`, separate from `emailed_at` (the column is added by `migrate.php`, so
run it on upgrade). Per run at most 10 alerts are sent individually, newest first, followed by one
"N more alerts" message; alerts older than 24 h are never pushed, so an ntfy outage cannot flood
the phone afterwards. A failing ntfy call (timeout, 4xx/5xx) logs a warning without the token,
leaves the alerts pending for the next run and never affects evaluation or email. Check the setup
with `php bin/test-notification.php`, which sends one test message through every configured channel
(exit 1 if one fails).

**Alert rules** (edited on `/alerts`, stored in the global config; 0 switches a rule off):

| Rule | Default | Raised when | One alert per |
|------|---------|-------------|---------------|
| Limit reached | on | a request reports windows counted against a time budget that has no time left (a budget a parent locked does not count) | budget, child and day |
| Device offline | 60 min | an enrolled, not revoked device that reported before has been silent that long | outage (identified by the device's last contact) |
| Unclassified | 30 min | a child's unclassified windows add up to that much in one day | child and day |

**Evaluation cost.** After each `/v1/rx` for a tracked child the server dispatches
`EvaluateAlertsCommand`: limit reached costs nothing extra (it reads the result already computed
for the response), the unclassified check scans one day of one child's activity only when the request
contained an unclassified window and the day's alert does not exist yet, and the offline check reads the
small `devices` table. A condition that already raised its alert costs one indexed lookup. Failures
are logged and never fail the request. **Email is never sent inside a request**: alerts wait in the
`alerts` table (`emailed_at` empty) until `bin/evaluate-alerts.php` (every 10 minutes) sends them as one digest;
alerts older than 24 h are not emailed. That job also raises offline alerts, because when every PC is silent no
request arrives to trigger the check. A dismissed alert is not raised again for the same condition.

**Scheduling.** Quadlet: `wyt-report.timer` (Mondays 07:00) and `wyt-alerts.timer` (every 10 min) with
the Podman secret `wyt-smtp-password` (`printf '%s' "$PW" | podman secret create wyt-smtp-password -`; create it
with any value when the SMTP server needs no login). Kubernetes: `CronJob wyt-weekly-report` and `CronJob wyt-alerts`;
put `SMTP_HOST`, `MAIL_FROM`, `MAIL_TO` in the `wyt-config` ConfigMap and `SMTP_PASSWORD` in `wyt-secrets`
(optional key). Plain cron:

```
0 7 * * 1      cd /app && php bin/send-weekly-report.php
*/10 * * * *   cd /app && php bin/evaluate-alerts.php
```

### Web tier decision (P6-2)

Two containers, not one: php-fpm (the app image) and `nginx-unprivileged` (port 8080), in separate
Quadlet units or the same Kubernetes pod (`127.0.0.1:9000`). No supervisor process is needed and
each container gets its own limits and health checks. The nginx image is the stock one; the
static files are copied out of the app image into a shared volume at start (`wyt-assets` unit /
`assets` init container), which avoids a second image to build and keeps the files in sync with
the app version. Assets are not fingerprinted, so they are cached for 7 days rather than a year.
`/health` and `/ready` are both passed to PHP (`/health` does not touch the database).

## Parent access tokens

Access tokens let a parent's own tools use the parent API ([`api/parent-v1.md`](api/parent-v1.md)).
They need `AUTH_MODE=session`.

Create and revoke them on **Access tokens** in the menu (`/tokens`). The page lists the tokens of
every parent, with level, expiry and last use; any signed-in parent can revoke any of them. A new
token is shown once.

**Revoke any token that may have leaked** (pasted in a chat or a file that others can read, sent over
plain `http://`, or stored on a lost device), then create a new one. A revoked token stops working at
once.

API clients must use `https://` addresses. If your reverse proxy adds basic or forward auth, let
`/api/parent/` through without it: it would block the `Bearer` header.

To let an AI assistant use a token, see [`mcp/README.md`](../mcp/README.md). It sends the child's
activity data to the AI provider.

## Windows client download

`CLIENT_MSI_DIR` (empty = off) names a directory with the client installer. Parents see the newest
`*.msi` on the devices tab and can download it from `GET /downloads/windows-client` (parent session
required in `AUTH_MODE=session`; devices and anonymous visitors cannot reach it; every download is
audited as `DownloadWindowsClient`). The server only lists that directory: no file name comes from
the request, symlinks leaving the directory and non-`.msi` files are ignored, the file is streamed,
and its SHA-256 is cached by path, size and modification time (`$TWIG_CACHE_DIR/client-msi-hash.json`).
Nothing is fetched, built or signed by the server; Authenticode is not checked, so the page says the
build is unsigned. To publish a new build, copy it into the directory (Quadlet: `~/wyt/client`,
see `deploy/quadlet/README.md`; Kubernetes: `deploy/k8s/components/client-msi`).

## Metrics (P5-1)

`GET /metrics` returns Prometheus text format (0.0.4). It is **off by default**: with `METRICS_TOKEN`
unset (or shorter than 16 characters, which is logged as an error) it answers 404. Set a random
token (`openssl rand -hex 24`), also available as `METRICS_TOKEN_FILE` like every secret, and send
it as `Authorization: Bearer <token>`; a wrong or missing token gets 401. The comparison is
constant-time. The endpoint does not use the parent session (a scraper has none).

| Metric | Type | Labels | Meaning |
|--------|------|--------|---------|
| `wyt_http_requests_total` | counter | `route_group`, `status_class` | requests per group (`index`, `devices`, `legacy_client`, `v1_enroll`, `v1_config`, `v1_rx`, `v1_client_package`, `parent_api`, `auth`, `admin`, `other`) and `2xx`..`5xx` |
| `wyt_http_request_duration_seconds` | histogram | same | application time per request (buckets 5 ms to 10 s) |
| `wyt_http_exceptions_total` | counter | none | requests that ended in an unhandled exception (counted as `5xx`) |
| `wyt_db_errors_total` | counter | none | those exceptions whose cause is a PDO error |
| `wyt_devices_enrolled` | gauge | none | enrolled, not revoked devices |
| `wyt_device_last_seen_lag_seconds` | gauge | `device` (numeric id) | seconds since each enrolled device last contacted the server; devices that never reported are absent |

Nothing personal is exposed: labels are a fixed route vocabulary (unknown paths collapse into
`other`, so a scanner cannot create series) and numeric device ids. Child names, device names,
hostnames and window titles never appear. `/health`, `/ready` and `/metrics` are not counted.
404/405 raised by routing count as `4xx`, not as exceptions. Database errors that the code catches
itself (for example alert evaluation, which logs and continues) are not counted; failed probes
show up as `wyt_http_requests_total{status_class="5xx"}` and in the logs.

**Storage and cost.** Counters live in the database (tables `metrics_http`, `metrics_events`), so
every php-fpm replica adds to the same totals and a restart loses nothing. A per-replica
in-memory or APCu counter would need a replica label and would reset on every php-fpm worker
recycle. Recording a request is one `INSERT ... ON DUPLICATE KEY UPDATE` on a primary key
(group x status class x duration bucket, a few hundred rows in total, never growing), about one
extra millisecond of query time per request. Concurrent requests that hit the same row serialize
for the duration of that single statement; at household scale (a few devices posting about once a
minute) that is negligible, and it would need a different design (per-replica rows, batching)
before it matters at hundreds of requests per second. Recording is best effort: a failure
(database down, table missing before migration) is logged as a warning and never changes the
response. The counters are cumulative from the first request after `bin/migrate.php`; Prometheus
`rate()` and `increase()` handle that. To reset them: `TRUNCATE metrics_http; TRUNCATE metrics_events;`.

### Network exposure

`/metrics` must be reachable by the scraper and not by the public.

- **nginx**: the public listener (8080) answers `/metrics` with 404. A second listener on **9145**
  serves nothing but `/metrics`. Never publish port 9145 to the host or route it in the ingress.
- **Quadlet**: `wyt-web` does not publish 9145; a Prometheus container on the `wyt.network` network
  scrapes `wyt-web:9145`. Put `METRICS_TOKEN=...` in `~/.config/wyt/wyt.env` (mode 600) and restart `wyt-php`.
- **Kubernetes**: the Service has a `metrics` port (9145), cluster-internal; the Ingress routes only
  `http`. `networkpolicy.yaml` allows 9145 only from the `monitoring` namespace (patch the selector in
  your overlay) and keeps 8080 open as before; it needs a CNI that enforces NetworkPolicy, otherwise the
  bearer token is the only protection. Add `METRICS_TOKEN` to the `wyt-secrets` Secret (the key is optional).
- **HTTPS redirect**: `/metrics` is exempt from `FORCE_HTTPS`, like `/health`, because scrapers call
  the pod or container over plain HTTP inside the private network (a 308 would just fail the scrape and
  Prometheus does not follow it to a different scheme by default). Because the token then travels in
  clear text, never expose the endpoint beyond that network; if you must scrape across an untrusted
  network, terminate TLS in front of port 9145 yourself.

### Scrape config and alerts

```yaml
# prometheus.yml
scrape_configs:
  - job_name: wyt
    metrics_path: /metrics
    scrape_interval: 30s
    authorization:
      type: Bearer
      credentials_file: /etc/prometheus/secrets/wyt-metrics-token   # file holds the token
    static_configs:
      - targets: ["wyt-web:9145"]          # Kubernetes: wyt.wyt.svc:9145
```

```yaml
# wyt-alerts.rules.yml
groups:
  - name: wyt
    rules:
      - alert: WytDown
        expr: up{job="wyt"} == 0
        for: 5m
        annotations: { summary: "Wasted Youth Tracker is not scrapeable (down, database down or wrong token)" }
      - alert: WytServerErrors
        expr: sum(rate(wyt_http_requests_total{status_class="5xx"}[10m])) > 0.02
        for: 10m
        annotations: { summary: "The tracker is returning 5xx responses" }
      - alert: WytDatabaseErrors
        expr: increase(wyt_db_errors_total[15m]) > 0
        annotations: { summary: "Requests are failing on database errors" }
      - alert: WytSlowRx
        expr: histogram_quantile(0.95, sum by (le) (rate(wyt_http_request_duration_seconds_bucket{route_group="v1_rx"}[15m]))) > 1
        for: 15m
        annotations: { summary: "p95 of /v1/rx is over one second" }
      - alert: WytDeviceSilent
        expr: wyt_device_last_seen_lag_seconds > 3600
        for: 10m
        annotations: { summary: "Device {{ $labels.device }} has not reported for over an hour" }
```

`WytDeviceSilent` overlaps with the in-app device-offline alert (see "Weekly report and alerts");
use whichever channel you read. A PC that is switched off overnight will trip it, so restrict it
to the hours you care about or raise the threshold.
