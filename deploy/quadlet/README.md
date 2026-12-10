# Podman Quadlets

Rootless systemd units for the server: MySQL, a one-shot migration, php-fpm, nginx, and a daily
backup timer. Requires Podman 5.x (Quadlet `Notify=healthy`, `Secret=`) and systemd.

> **Status: not yet run.** These files were written but not started on a Podman host. They also
> expect the production image from backlog task P6-1 (code, `vendor/` and `public/` baked in,
> non-root); until that image is published `ghcr.io/aldarien/wasted-youth-tracker` will not work.
> Check the first start with `journalctl --user -u wyt-php -u wyt-web` and adjust.

```
host reverse proxy (TLS, basic auth) -> 127.0.0.1:8081 wyt-web (nginx) -> wyt-php:9000 (php-fpm) -> wyt-db (MySQL)
                                                  \-> volume wyt-public (static assets, copied from the image)
```

| File | Role |
|------|------|
| `wyt.network` | private network `wyt` (containers reach each other by name) |
| `wyt-db.volume`, `wyt-public.volume`, `wyt-backup.volume` | MySQL data, static assets, backups |
| `wyt-db.container` | MySQL 8 (optional: use an external DB instead and drop this unit) |
| `wyt-migrate.container` | one-shot `php bin/migrate.php`, runs before the app |
| `wyt-assets.container` | one-shot copy of `public/` from the image into `wyt-public` |
| `wyt-php.container`, `wyt-web.container` | the application |
| `wyt-prune.container`, `wyt-prune.timer` | daily `php bin/prune.php` (03:10): expired sessions, retention pruning |
| `wyt-report.container`, `wyt-report.timer` | weekly report (Mondays 07:00) by email and/or ntfy; both optional, with neither it just logs and exits 0 |
| `wyt-alerts.container`, `wyt-alerts.timer` | `php bin/evaluate-alerts.php` every 10 minutes: offline alerts, email digest |
| `wyt-backup.container`, `wyt-backup.timer`, `backup.sh` | daily `mysqldump` (03:30), 14 days kept |
| `wyt.env.example` | non-secret settings |
| `../nginx/default.conf.template` | nginx config template (copied next to the units on install) |

## Deploying with `wyt-deploy` (terminal UI)

Instead of copying files by hand, `deploy/wyt-deploy.py` fetches the deployment files of a
release from GitHub and puts each one where `deploy/manifest.json` says: the Quadlet units to
`~/.config/containers/systemd`, the timers to `~/.config/systemd/user`, the nginx template,
`backup.sh` and `fetch-client.py` to `~/.config/wyt`, and the tool itself to `~/.local/bin`. It
needs only Python 3 (standard library), which Ubuntu Server has.

First time (a private repository needs the read-only token of the "fetch client" section, in a
file; a public one needs nothing):

```sh
mkdir -p ~/.config/wyt ~/.local/bin
printf '%s' 'github_pat_...' > ~/.config/wyt/github_token && chmod 600 ~/.config/wyt/github_token
echo '{"repo": "Aldarien/wasted-youth-tracker", "token_file": "~/.config/wyt/github_token"}' > ~/.config/wyt/deploy.json
curl -fsSL -H "Authorization: Bearer $(cat ~/.config/wyt/github_token)" -H "Accept: application/vnd.github.raw" \
  "https://api.github.com/repos/Aldarien/wasted-youth-tracker/contents/deploy/wyt-deploy.py?ref=v0.1.4" \
  -o ~/.local/bin/wyt-deploy && chmod +x ~/.local/bin/wyt-deploy
wyt-deploy
```

The units in the repository say `Image=...wasted-youth-tracker:latest`, and Quadlet cannot expand
variables in `Image=`. When you deploy a release (`vX.Y.Z`), `wyt-deploy` therefore writes the
exact version into the units (`:0.1.5`) and pulls that tag, so a deploy always runs what you chose
and never a stale local `latest`. A branch deploy keeps `:latest`.

`wyt-deploy` looks for the container runtime of the host (podman, then docker, then kubectl) and
prints it as a note. You can set it with `--runtime`, the `WYT_RUNTIME` variable or `"runtime"` in
`deploy.json`. Only **podman** (these Quadlet units) is installed for so far; with `docker` or
`k8s` the tool stops with a message. For Kubernetes use the manifests in `deploy/k8s`
(`kubectl apply -k`).

Afterwards `wyt-deploy` updates itself like any other file. The header of the screen shows the
installed version (read from the units), the chosen one, and "up to date" or how many files there
are to review. Files are listed by name under their folder, with the full path of the highlighted
one below the list. The states are **new**, **update** (the repository changed, your copy did
not), **EDITED** (you changed the file here: it is a conflict and is not selected), **same** and
**keep** (your `wyt.env`, copied once and never touched again); **same** and **keep** are hidden
until you press `.`. On a wide terminal (110 columns or more) the right half shows the diff of the
file under the cursor.

Keys (`?` shows them): up/down, PgUp/PgDn and Home/End move, Space toggles a file, `a` selects the
safe ones, `n` none, `d` opens the diff full screen, `[` and `]` scroll it beside the list, `v`
picks another release or a branch, `i` shows its release notes, `p` the folders, `e` the settings
files, `l` the local settings (required mounts and unit override lines), `q` quits. Esc cancels a
menu or a text prompt. New and updated files are preselected, and so are updates of the optional
files you installed; optional files you never installed (the database unit, the report and
fetch-client units, the email and ntfy drop-ins) are not.

**Applying.** Enter shows one confirmation with the files to write, the image to pull (`p` turns
it off) and the units to restart (`r` turns it off); `y` goes ahead. Each step appears as it
happens, and the same lines stay in the terminal after you leave. If the pull fails nothing is
restarted, so the running containers keep serving.

**Where the files go.** The defaults are the rootless standard folders. Change any of them with
`p` in the screen: it lists the five folders, Enter opens a **folder browser** (Enter opens a
folder, Backspace goes up, `s` chooses the folder shown, `m` makes a new one, `/` types a path,
`.` shows hidden folders), `t` types a path instead, `r` resets one to its default and `w` saves
to `~/.config/wyt/deploy.json` and plans again. Or use the command line:

| Setting (`deploy.json` / flag) | Default | What lives there |
|---|---|---|
| `units_dir` / `--units-dir` | `~/.config/containers/systemd` | `.container`, `.volume`, `.network` files and drop-in folders |
| `timers_dir` / `--timers-dir` | `~/.config/systemd/user` | `.timer` files |
| `config_dir` / `--config-dir` | `~/.config/wyt` | `wyt.env`, nginx template, `backup.sh`, `fetch-client.py` |
| `client_dir` / `--client-dir` | `~/wyt/client` | the Windows client folder mounted into `wyt-php` |
| `tool_dir` / `--tool-dir` | `~/.local/bin` | `wyt-deploy` itself |

Add `--save` to a command line to remember what you passed (`wyt-deploy --config-dir /srv/wyt/config --save`).
The units keep their systemd specifiers (`%E/wyt` for the config files, `%h/wyt/client` for the
client folder) exactly as in the repository, so they are never rewritten. If you put the config or
client folder somewhere else, link it to where the units look (`ln -s /srv/wyt/config ~/.config/wyt`)
and the tool warns you when that is missing. Folders must be absolute, without spaces, `:`, `,`
or `%`. Quadlet and systemd read only fixed folders for units and timers: a custom `units_dir` or
`timers_dir` must be one they scan or be linked into it (the tool warns when it is not). Use `--settings FILE` if the settings
file itself should live elsewhere; the record of what was deployed sits next to it.

**Your local changes: drop-ins.** The tool only ever writes the files in `manifest.json`; the
drop-ins you made yourself (`wyt-web.container.d/labels.conf`, an SMTP `smtp.conf`, ...) are never
read, changed or deleted, and systemd merges them over the base units. Two settings in
`deploy.json` generate drop-ins for you, so the same lines are not typed per unit:

```json
{
  "requires_mounts_for": ["/mnt/data"],
  "overrides": {
    "wyt-web.container": {
      "Container": ["Network=traefik.network", "Label=traefik.enable=true",
                    "Label=traefik.http.routers.wyt.rule=Host(`wyt.example.internal`)"]
    }
  }
}
```

`requires_mounts_for` writes `<unit>.container.d/10-wyt-mounts.conf` with
`RequiresMountsFor=` for every unit (use it when the data lives on another disk), and
`overrides` writes `<unit>.d/50-local.conf` with the sections and `Key=Value` lines you give
(one line per entry, any section such as `Unit`, `Container`, `Service`). These generated files
show in the list as group `local` (press `l` in the screen to edit both settings: `a` picks a mount with the folder browser, `o` picks a unit and a section from menus and takes a `Key=Value` line, `x` removes a row, `w` saves and plans the drop-ins), are updated when the setting changes, and count as a conflict
if you edit them by hand. If you already wrote the same lines yourself, delete your copy: lists
such as `Label=` would otherwise be applied twice. Removing a setting does not delete the file it
made: delete it by hand.

**`wyt.env` in the screen.** Press `e` to edit `wyt.env` (in the config folder). The list covers
the settings the application reads (database, web and login, logging, email, ntfy, the client
folder), each with a one-line hint and validation (true/false, numbers, the allowed choices).
Enter changes a value: true/false and choice settings open a **menu** (the current value is
highlighted, `(unset)` removes it), `DB_HOST` offers the names of your running containers, and
other settings ask for text. `-` unsets it (the line is commented out, other lines and comments stay),
`w` writes, with a backup. Passwords and tokens are not written to the file: on a secret row
Enter asks for the value without showing it and stores it as a Podman secret (`wyt-db-password`,
`wyt-smtp-password`, `wyt-ntfy-token`). Without a terminal: `wyt-deploy --env-show` and
`wyt-deploy --set FORCE_HTTPS=true --set MAIL_TO=a@example.org` (an empty value unsets). Restart
the units that read the file afterwards (`systemctl --user restart wyt-php wyt-migrate`).

**One settings file per context.** By default every setting lives in `wyt.env`. You can keep
them apart instead, one file per context:

| Context | Default file | Settings | Read by |
|---|---|---|---|
| `app` | `wyt.env` | web, login, logging, client folder (and anything unknown) | every application unit |
| `db` | `db.env` | `DB_HOST`, `DB_NAME`, `DB_USER` | php, migrate, prune, alerts, report |
| `email` | `email.env` | `SMTP_*`, `MAIL_*` | alerts, report |
| `ntfy` | `ntfy.env` | `NTFY_*` | alerts, report |
| `fetch` | `fetch-client.env` | `GITHUB_REPO` | fetch-client |

`wyt-deploy --split-env` moves the known settings of an existing `wyt.env` into those files
(your comments and unknown lines stay, secrets are never moved, every changed file gets a backup,
an existing `db.env` keeps its own lines) and saves the layout. Run `wyt-deploy` again afterwards:
the units are rewritten with one `EnvironmentFile=` per context they read. Quadlet passes that
value to `podman --env-file` as a path (the `-` prefix for "optional" is systemd `[Service]`
syntax and breaks it), so every listed file must exist: the tool creates the missing ones empty
(`email.env`, `ntfy.env`, `fetch-client.env`, `db.env`) and never overwrites an existing one. To use other file names, set them in `deploy.json`; contexts you leave out stay in `wyt.env`:

```json
{"env_files": {"db": "db.env", "fetch": "client-fetch.env", "email": "mail.env"}}
```

The `e` screen and `--set` / `--env-show` follow the layout: each setting is read from and written
to the file of its context (a missing file is created with mode 0640), and the screen shows the
file name per row. With the single `wyt.env` the units are identical to the repository's.

**Choosing the file of a context in the screen.** The file column of the `e` screen shows where
each setting lives; with the default layout every row says `wyt.env`. Put the cursor on any row of
a context (for example an `SMTP_` row for `email`), press `f` and pick one of the `.env` files
that exist or "a new file name" and type it (`mail.env`):
the tool moves that context's settings there (with backups), remembers the name in `deploy.json`
and plans the units again, so apply them from the file list afterwards. `S` splits every context
into its default file at once, like `--split-env`. Typing the name of the file another context uses
puts both contexts in that file.

Every replaced file is first saved as `<name>.bak-<time>`. Your local edits belong in drop-ins
(`wyt-web.container.d/*.conf`) so updates do not conflict. The image is
`ghcr.io/<owner>/wasted-youth-tracker:<version>`.

Without a terminal: `wyt-deploy --plan` (print only), `--plain` (list and ask once), `--yes`
(apply new and updated files, never conflicts), `--ref v0.1.4` (a release or branch). The tool
never uses a path from the downloaded archive (only the manifest's), refuses world-writable
modes and `..`, and sends the token only to the GitHub API. `deploy/test-wyt-deploy.py` tests it
against a stub GitHub; it has not run against GitHub itself.

**Keeping your own edits of a unit.** On an edited Quadlet unit (conflict) press `m`: the tool
compares it with the repository version and lists every line you changed, one per row. Space keeps
or ignores a line (`a` all, `n` none), Enter saves the kept ones as `overrides` in the settings
(written to `<unit>.d/50-local.conf`) and selects the unit, so the next apply replaces the file
with the repository version and your lines survive. Repository lines you removed cannot be
removed by a drop-in and are listed in red. Without a terminal: `wyt-deploy --adopt UNIT` shows
the numbered lines and asks which to keep (`all`, `none` or `1,3`); with `--yes` it keeps all.

**Your own drop-ins.** Any `*.conf` you created in `<unit>.container.d/` or `<unit>.service.d/` (and
`<timer>.timer.d/`) next to a unit of the release is listed in the screen as group `yours`, marked
`keep`: you can read it with `d`, and the tool never selects, writes or removes it.

## Install (rootless)

```sh
# 1. Secrets (never put the passwords in files or the environment file)
printf '%s' 'change-me-app' | podman secret create wyt-db-password -
printf '%s' 'change-me-root' | podman secret create wyt-db-root-password -

# 2. Settings and templates
mkdir -p ~/.config/wyt ~/.config/containers/systemd
cp deploy/quadlet/wyt.env.example ~/.config/wyt/wyt.env
cp deploy/nginx/default.conf.template ~/.config/wyt/default.conf.template
cp deploy/quadlet/backup.sh ~/.config/wyt/backup.sh

# 3. Units
cp deploy/quadlet/*.network deploy/quadlet/*.volume deploy/quadlet/*.container ~/.config/containers/systemd/
# Timers are plain systemd units: Quadlet ignores them in that folder, systemd reads them here.
mkdir -p ~/.config/systemd/user
cp deploy/quadlet/*.timer ~/.config/systemd/user/

# 4. Start (keep running after logout)
loginctl enable-linger "$USER"
systemctl --user daemon-reload
systemctl --user start wyt-web.service wyt-prune.timer wyt-backup.timer
# Optional. The alerts timer works without email (alerts show in the UI). For email, configure
# SMTP_* / MAIL_* in wyt.env and add the smtp.conf.example drop-in (see "Email" below):
# systemctl --user start wyt-report.timer wyt-alerts.timer
```

`wyt-web` pulls in `wyt-php`, `wyt-assets` and `wyt-migrate`; `wyt-migrate` pulls in `wyt-db`.
Start order is therefore db (healthy) -> migrate -> php + assets -> web.

Check:

```sh
curl -i http://127.0.0.1:8081/health        # 200 {"status":"ok"}
curl -i http://127.0.0.1:8081/ready         # 200 once the database answers
systemctl --user status wyt-web wyt-php wyt-db
```

Put the TLS reverse proxy in front as described in `docs/tls-lan.md` and keep `FORCE_HTTPS=true`.

## Email (optional)

SMTP is optional. Without it the alerts appear in the UI and the weekly report is at `/report`;
`wyt-alerts` runs fine without any secret. To send email: set `SMTP_HOST`, `MAIL_FROM` and `MAIL_TO` in
`wyt.env`, create the secret (`podman secret create wyt-smtp-password -`) and add the drop-in
`smtp.conf.example` to the unit as `~/.config/containers/systemd/wyt-alerts.container.d/smtp.conf`
(same for `wyt-report.container.d` when the weekly report should be emailed). Then `systemctl --user daemon-reload`.

## Notifications: ntfy (optional)

Besides email, new alerts can be pushed to an [ntfy](https://ntfy.sh) topic on your own server.
Set `NTFY_URL` in `wyt.env` to the full topic URL (`https://ntfy.vm.internal/wyt-alerts`; no
credentials in it). For a protected topic create an access token in ntfy and store it as a Podman
secret, then add the drop-in `ntfy.conf.example` to `wyt-alerts` (and `wyt-report.container.d` for the weekly report summary):

```sh
printf '%s' "tk_yourtoken" | podman secret create wyt-ntfy-token -
d=~/.config/containers/systemd/wyt-alerts.container.d; mkdir -p "$d"; cp ntfy.conf.example "$d/ntfy.conf"
systemctl --user daemon-reload
```

The base unit does not require the secret (it is optional), so a public topic needs only
`NTFY_URL`. `wyt-alerts` (every 10 minutes) publishes each new alert once; it sends at most 10
messages per run (newest first) plus one "N more alerts" line, never alerts older than 24 h, and an
unreachable ntfy server only logs a warning and is retried on the next run. Email and ntfy are
independent. `podman exec <wyt-php container> php bin/test-notification.php` sends a test message, but
only with what `wyt-php` itself has: it does not get the drop-ins of `wyt-alerts` (token, certificate
authority) or a separate `ntfy.env`. What `wyt-alerts` did is in `journalctl --user -u wyt-alerts`.

## A private certificate authority (optional)

When your ntfy or mail server has a certificate from your own authority, the jobs fail with
`certificate verify failed`: containers do not use the host's trusted certificates. Give them the
authority's **root** certificate (PEM, not the intermediate, never the key; subject and issuer are the
same in `openssl x509 -in file -noout -subject -issuer`), once:

```sh
cp your-root-ca.crt ~/.config/wyt/internal-ca.pem
for u in wyt-alerts wyt-report; do
  d=~/.config/containers/systemd/$u.container.d; mkdir -p "$d"; cp ca.conf.example "$d/ca.conf"
done
systemctl --user daemon-reload
```

Public certificates stay trusted. With `wyt-deploy`, select the two `ca.conf` entries (group `ca`)
after the certificate is in place: a unit with the drop-in does not start without the file. To check
the connection to ntfy the way the job makes it (use `ntfy.env` too when the settings are split):

```sh
podman run --rm --network wyt --env-file ~/.config/wyt/wyt.env \
  -v ~/.config/wyt/internal-ca.pem:/etc/wyt/internal-ca.pem:ro,z -e SSL_CERT_FILE=/etc/wyt/internal-ca.pem \
  ghcr.io/aldarien/wasted-youth-tracker:latest \
  php -d display_errors=stderr -r 'echo file_get_contents(getenv("NTFY_URL")) === false ? "failed\n" : "reached\n";'
```

`reached`, or an HTTP 401/403 (the check sends no token), means the certificate is accepted.

## Behind Traefik

Only `wyt-web` (nginx) is public-facing; `wyt-php` and `wyt-db` stay on the private `wyt` network.
`wyt-web.container` has a commented block of Traefik labels; uncomment it and adjust:

1. **Network:** `wyt-web` must share a network with the Traefik container. Add a second
   `Network=` line for it (the name Traefik uses, or its `.network` Quadlet file) and keep
   `traefik.docker.network` pointing at it. Remove `PublishPort=` if Traefik is the only way in.
2. **Router:** a `Host(...)` rule for your name, the HTTPS entry point (`websecure` in most
   setups) and `tls=true`. If the certificate comes from a wildcard in Traefik's static or file
   configuration, no resolver label is needed; with an ACME resolver add `tls.certresolver`.
3. **Service:** the port is `8080` (nginx-unprivileged), and `/health` is the health check path.
4. **Labels need the Docker/Podman provider:** Traefik must read the Podman socket (the
   rootless `podman.socket`) with `exposedByDefault=false`; this is how your existing services
   already work. Reload with `systemctl --user daemon-reload` and restart `wyt-web`.
5. **Headers:** Traefik sends `X-Forwarded-Proto: https`, which the app needs with
   `FORCE_HTTPS=true`. Do not publish the app on any other address, so nobody can reach it
   without going through Traefik.

Nothing else is exposed: no label on `wyt-php`, `wyt-db` or the one-shot jobs.

## Offering the Windows client

The server never downloads or builds the installer (the repository is private and CI artifacts need
a token); you put the file on the host and the app offers the newest one to logged-in parents, on
the devices tab, with its SHA-256 and an "unsigned installer" hint.

`wyt-php.container` mounts `~/wyt/client` read-only at `/srv/client` and `wyt.env.example` sets
`CLIENT_MSI_DIR=/srv/client` (the unit creates the folder on start). To publish a build:

1. In GitHub Actions open the run that built the client and download the artifact
   `wasted-youth-tracker-msi-UNSIGNED` (a zip with `wasted-youth-tracker.msi` and
   `wasted-youth-tracker-setup.exe`); unzip it. A GitHub Release has both files, already named
   `wasted-youth-tracker-X.Y.Z.msi` and `wasted-youth-tracker-X.Y.Z-setup.exe`.
2. Copy them to the host, named with the version: `scp wasted-youth-tracker-0.1.4.msi
   wasted-youth-tracker-0.1.4-setup.exe host:wyt/client/`. They must be world-readable
   (`chmod 644`); no restart is needed. The **setup `.exe`** is what a parent double-clicks (it asks
   Windows for administrator rights itself); the plain `.msi` needs an administrator PowerShell.
3. Open the devices tab as a parent: the card shows file name, version, size and SHA-256. Compare
   the hash with `sha256sum` on the host.

The version is read from the file name (`...-X.Y.Z.msi` or `...-X.Y.Z-setup.exe`); with several
files the highest version wins, and at the same version the setup `.exe` is the one offered (file
date if names carry no version). The "Add device" page names the newest `.msi` in its PowerShell
command. `wyt-fetch-client` downloads both files of the latest release; with that unit installed, the
`wyt-deploy` screen offers to run it when the latest release is newer than the installer in the folder.
After a successful fetch it removes the `wasted-youth-tracker-...-X.Y.Z.msi` and `...-setup.exe` files
of versions older than that release (newer files and other names stay); without the unit, remove old
files when you like. Without a file, or
without `CLIENT_MSI_DIR`, no card is shown and the download URL answers 404. To switch the feature
off delete `CLIENT_MSI_DIR` from the env file and the `Volume=` line from `wyt-php.container`.

### Fetching the client from a private GitHub release

Instead of copying the file by hand, a one-shot unit can download it from the repository's
latest release (the `vX.Y.Z` tag creates one with the `.msi` and its `.sha256`). The token
stays on the host as a Podman secret, only the fetch container reads it, and the web containers
never see it. Optional; nothing here changes the app.

1. In GitHub, **Settings, Developer settings, Personal access tokens, Fine-grained tokens**:
   resource owner = you, **Only select repositories** = this repository, repository permission
   **Contents: Read-only** and nothing else, expiry up to one year (put the renewal date in your
   calendar: an expired token makes the unit fail and keeps the last downloaded MSI).
2. On the host:
   ```sh
   printf '%s' 'github_pat_...' | podman secret create wyt-github-token -
   echo 'GITHUB_REPO=Aldarien/wasted-youth-tracker' >> ~/.config/wyt/wyt.env
   cp deploy/quadlet/fetch-client.py ~/.config/wyt/
   cp deploy/quadlet/wyt-fetch-client.container ~/.config/containers/systemd/
   cp deploy/quadlet/wyt-fetch-client.timer ~/.config/systemd/user/
   systemctl --user daemon-reload
   systemctl --user start wyt-fetch-client       # once, now
   journalctl --user -u wyt-fetch-client -n 20
   systemctl --user enable --now wyt-fetch-client.timer   # then daily at about 04:20
   ```
3. The script checks the download against the release's `.sha256` file and refuses a release
   without one, a name that is not `wasted-youth-tracker-X.Y.Z.msi`, or a mismatch; it replaces
   the file atomically, so the app never serves a partial download. The token is sent only to
   `api.github.com`, not to the storage host the download is redirected to, and is never logged.
   To rotate the token: `podman secret rm wyt-github-token`, create it again, run the unit once.

`deploy/quadlet/test-fetch-client.py` tests the script against a stub GitHub
(`python3 deploy/quadlet/test-fetch-client.py`); it has not been run against GitHub itself.

## Upgrade and rollback

```sh
podman pull ghcr.io/aldarien/wasted-youth-tracker:<tag>   # the tag the Image= lines name (latest by default)
systemctl --user restart wyt-migrate wyt-assets wyt-php wyt-web
```

Pull first, restart after: a running container keeps the image it started with, and a restart
before the pull just starts the old one again. The units that run the application image are
`wyt-migrate` (applies database changes), `wyt-assets` (copies the new CSS/JS into the volume),
`wyt-php` and `wyt-web` (nginx; restart it after php so it finds the new container), in that order
(`wyt-php` and `wyt-web` also follow from `Requires=`). The timer jobs (`wyt-alerts`, `wyt-report`,
`wyt-prune`, `wyt-fetch-client`) start a new container on every run, so they use the new image by
themselves; the database (`wyt-db`) and `wyt-backup` use the MySQL image and are not restarted.
`wyt-deploy` does this itself: it asks to pull the image the units name, then restarts those units.
To do either without changing any file, press `u` (pull) or `r` (restart) in the wyt-deploy screen, or run
`wyt-deploy --pull`, `wyt-deploy --restart` or both. They act on the image the installed units name.
Note that `podman pull ...:0.1.3` does **not** update a local `:latest` tag: pull the tag the
units use.

Pin a version tag in the three `Image=` lines instead of `latest` for predictable rollbacks: set
the previous tag and restart the same units. Take a backup first
(`systemctl --user start wyt-backup.service`).

## Notes

- Parent sessions are stored in the database (`SESSION_DRIVER=database`), so restarting `wyt-php`
  does not log parents out. The database password can alternatively be mounted as a file
  (`Secret=wyt-db-password,target=/run/secrets/db_pass` + `Environment=DB_PASS_FILE=...`); see
  `docs/operations.md`.
- The containers use `ReadOnly=true` with tmpfs for `/tmp` (and `/etc/nginx/conf.d`). If the app
  or nginx complains about a read-only path, fix the path rather than dropping `ReadOnly`.
- Prune runs daily from `wyt-prune.timer` (`php bin/prune.php`); the retention policy is set in the admin UI.
- Restore: see `docs/operations.md` (restore drill).

## Verification status

Verified in Docker (not Podman) on 2026-12-01 with `server/scripts/verify-prod-image.sh`: the
production image, migration, asset copy and nginx-unprivileged with the same env file, read-only
root, `/tmp` tmpfs, dropped capabilities and `no-new-privileges`; `/health`, `/ready`, `/` and
static assets answered and logs went to stderr (see `docs/operations.md`, "Production image").
That run found that `/etc/nginx/conf.d` needs a tmpfs that uid 101 can write: Docker takes `uid=101,gid=101`, Podman only `mode=1777` (found on the real host).
Still to be checked on a real rootless Podman host: Quadlet generation and unit ordering, Podman
secrets (`wyt-db-password`), `%E` paths, volume copy-up ownership of `wyt-public`, SELinux
labels, the backup and timer units, and `loginctl enable-linger` behaviour.
