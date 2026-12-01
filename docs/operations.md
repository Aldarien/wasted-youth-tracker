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
`/etc/nginx/conf.d` tmpfs, so `wyt-web.container` now uses `Tmpfs=/etc/nginx/conf.d:uid=101,gid=101`.
Known, unchanged: an unknown route such as `/login` (parent login not merged here) answers 500
rather than 404.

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
| Weekly report | not implemented (backlog P4-1) | - |

All of them exit non-zero with a one-line message on stderr on failure, and are safe to re-run.

### Web tier decision (P6-2)

Two containers, not one: php-fpm (the app image) and `nginx-unprivileged` (port 8080), in separate
Quadlet units or the same Kubernetes pod (`127.0.0.1:9000`). No supervisor process is needed and
each container gets its own limits and health checks. The nginx image is the stock one; the
static files are copied out of the app image into a shared volume at start (`wyt-assets` unit /
`assets` init container), which avoids a second image to build and keeps the files in sync with
the app version. Assets are not fingerprinted, so they are cached for 7 days rather than a year.
`/health` and `/ready` are both passed to PHP (`/health` does not touch the database).
