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
