# Improvement plan

Status: draft, based on the code at `develop` (9cd5818). Phases are ordered by
risk reduction first, then reach. Each item is meant to be one small feature branch.

## Findings that drive the order

- The server has **no application-level authentication**. `POST /` (admin actions)
  and `POST /rx` (client reports, user name taken from the request body) rely entirely on
  a reverse proxy. Anyone who can reach `/rx` can post activity as any child.
- The client keeps the server URL and basic-auth credentials in a plaintext `wasted.ini` (to be replaced by enrollment, see Phase 1)
  and can be stopped from Task Manager or removed from autostart.
- The `/rx` wire format is an ad-hoc text protocol (`iso-8859-1`, tab-separated, no version).
- The newest UI features (quick block, one-click rules, Sites tab) have little test
  coverage; the dashboard bug fixed in a22abdf was not caught by any test.
- `text.md` describes the old upstream install flow, not Docker + `.env`.

## Phase 0 - Hygiene (small, do first)

1. Add `"require": {"php": "^8.4"}` to `server/composer.json`.
2. Add `server/logs/` to `server/.gitignore`.
3. Add `DashboardQueryService` tests with fake repositories (per-site time, live status,
   multi-user `$from` regression).
4. Run the frontend tests and asset build in CI so stale assets fail the build.
5. Rewrite the install/ops sections of `text.md` for the Docker + `.env` setup; drop the
   upstream-only steps (`common/config-sample.php`, shared-host upload).
6. Provide a `scripts/test-gate.sh` that starts a disposable MySQL and runs PHPStan + PHPUnit.

## Phase 1 - Security

1. **Parent login** for the web UI: session auth, password hash, CSRF tokens on all POSTs,
   rate limiting. Keep the proxy-auth mode as an option via a setting.
2. **Device enrollment with client-generated keys** (replaces the shared basic-auth
   credentials and `wasted.ini`):
   - "Add device" in the UI creates a household-level device record (not tied to one
     child) and a single-use enrollment token (expires in about 24 h, stored hashed).
   - The client generates its own Ed25519 key pair and registers the public key with the
     token on first run; the server never sees the private key, and the token is burned.
   - `/rx` and `/config` require a request signature (timestamp + nonce against replay).
     The device key identifies the machine; the child is resolved server-side from the
     reported Windows account (below), never from a user name typed in the request.
   - Account mapping (device <-> child is many-to-many): a table of device, Windows
     account (SID + name) and child, edited by the parent in the UI. A device can serve
     several children (one Windows account each) and a child can use several devices.
     Limits and history stay per child and are summed across that child's devices.
   - Unmapped accounts are recorded as "unassigned" on first sight; the parent assigns
     them to a child, marks them "parent / untracked", or applies a default limit.
   - UI lists devices with last-seen and mapped accounts. Revoking a device's public key
     stops reporting for every account on that machine; unmapping an account stops only
     that account.
   - Limit: two children sharing one Windows account cannot be told apart; document
     "one Windows account per child".
   - Limit: a child with local admin rights can still extract the key or stop the
     service; this protects against a standard-user child.
3. Enforce TLS (HSTS, redirect) and document the Raspberry Pi / LAN setup.
4. Audit-log parent actions (unlock, block, rule changes).

## Phase 2 - Client API contract

1. Document `/config` and `/rx` (OpenAPI or a markdown spec) and add `/v1` prefix.
2. Move to JSON (UTF-8). The legacy text endpoint is dropped when the Rust client ships (no AHK compatibility period, see Phase 3).
3. Add contract tests that run the same fixtures against the PHP server and, later, the client.
4. Move client defaults (ignored processes, warning thresholds, grace period) from the AHK
   `TODO`s to server config.

## Phase 3 - Installable Rust client

1. **Spike**: Windows service (`windows-service`) + per-session helper (named pipe) that
   shows warnings and closes windows; `windows-rs` for foreground window, process name,
   idle time.
2. Reach feature parity with the AHK client, **specified from its source**
   (`client/Wasted Youth Tracker.ahk`); AutoHotkey is not installed or run for comparison.
   First write the AHK behavior down as a spec and turn each line into a Rust unit or
   integration test (with a fake clock and fake window list). Behaviors to cover:
   - Poll the server every `sample_interval_seconds` (default 15) with the open window
     titles, process names and hostnames; fetch limits/config from `/config`.
   - Include `watch_processes` that have no window (e.g. audio players); skip
     `ignore_processes` (defaults: explorer.exe, the client itself, LogiOverlay.exe).
     Detect hidden windows deliberately (the AHK has a TODO about this loophole).
   - Enforcement ladder per window: "time is low" warning (at 300 s remaining; make it
     configurable, per the AHK TODO), then "time is up" prompt, `grace_period_seconds`
     (default 30) before asking the window to close, `kill_after_seconds` (default 10)
     before killing the process. Only doom a window if its title still matches the
     originally doomed title (browser tabs).
   - Offline handling: tolerate a single failed request (standby/resume), and after
     `offline_grace_period_seconds` (default 60) of no successful contact close everything.
   - Status window with remaining time per limit, plus time-low / time-up dialogs and
     sounds (the AHK has a TODO on system sounds vs bundled audio).
   - Error reporting: last error line is sent to the server with each request.
   - `disable_enforcement` debug mode: no closing, show the tray icon. Otherwise no tray
     icon (the service has none anyway).
   - Known AHK TODOs to resolve instead of copy: process-name matching for ignores,
     config caching, and the `ShutdownTime` snippet (#52, last-activity timestamp check).
   Parity is signed off by a checklist run against a real Windows PC, not against AHK.
3. Local encrypted queue for offline activity; cached limits and the account-to-child
   mapping for enforcement while offline. The per-session helper reports the active
   Windows account (read from Windows by the SYSTEM service, so the child cannot spoof it)
   and the service signs the report with the device key.
4. Installer and enrollment:
   - One generic, code-signed MSI (`cargo-wix`) for everyone; the server never holds a
     signing key and never rebuilds the MSI per download.
   - Private key stored SYSTEM-only (DPAPI machine scope or TPM-backed); no config file
     with secrets on disk.
   - Token delivery, simple first: the UI shows `msiexec /i wyt.msi ENROLL_TOKEN=... SERVER=...`.
     Then a one-click download of a small signed bootstrapper that carries the token in the
     Authenticode unsigned-attribute area (does not invalidate the signature).
   - Parent-only uninstall.
5. Retire the AHK client: once the parity checklist passes, delete `client/` (the AHK
   script, `wasted.ini.example` and `snippets/`) in the same release that ships the Rust
   client. No side-by-side period; the legacy text `/rx` endpoint is removed at the same
   time (see Phase 2).

Open questions: Windows-only? Elevation / UAC model for the helper? How is uninstall
protected from the child account?

## Phase 4 - Parent experience

1. Weekly report per child (time per class, top sites), optionally emailed.
2. Alerts (limit reached, client offline, unclassified time spike).
3. Compare children, trend charts, history export (CSV).
4. "Unassigned accounts" prompt on the dashboard for newly seen Windows accounts.
5. Rule suggestions from unclassified titles (extend the one-click rule flow).
6. Mobile layout pass on the dashboard.

## Phase 5 - Operations

1. Health/readiness already exist; add metrics (requests, DB errors, client last-seen lag).
2. Backup/restore script and a documented restore drill.
3. Retention settings in the UI (pruning exists; expose it).
4. Release process: `release/<version>` squash, tag, published Docker image.

## Phase 6 - Container deployment (Podman Quadlets and Kubernetes)

The server is deployed as containers under Podman Quadlets (systemd) or Kubernetes. Today it
cannot be: `server/Dockerfile` installs the PHP extensions but never copies the application,
runs `composer install` or builds the assets (it only works in development through the
`.:/app` mount), and the image has no web tier. The tag workflow from Phase 5 would publish
that empty image, so it is corrected here.

1. **Production image**: multi-stage Dockerfile (composer `--no-dev` and asset build in a build
   stage; non-root runtime stage with the code baked in; no dev mount needed). Fix the tag
   workflow to publish it.
2. **Web tier**: nginx serving `public/` and the built assets in front of php-fpm, either as a
   second image with the assets baked in or one combined image; liveness `/health`,
   readiness `/ready`.
3. **Runtime hardening**: read-only root filesystem with writable tmpfs/`emptyDir` for logs and
   the Twig cache, logging to stderr only, no root, minimal capabilities.
4. **Stateless replicas**: store parent sessions in the database (file sessions break with more
   than one replica); the nonce store and device keys are already in the database.
5. **Config and secrets**: all settings from environment variables; document Podman secrets
   and Kubernetes Secrets for `DB_*` and any session or signing secrets.
6. **Migrations and jobs as one-shots**: `bin/migrate.php` as an init container / Job /
   `ExecStartPre`; prune, weekly report and backup as systemd timers or CronJobs.
7. **Podman Quadlets**: `.network`, `.volume`, `.container` (app, web, database) and migration
   and timer units, documented for rootless Podman.
8. **Kubernetes**: Deployment, Service, Ingress (TLS terminates there, `FORCE_HTTPS` plus
   `X-Forwarded-Proto`), migration Job and CronJobs, as Kustomize overlays or a Helm chart.
9. **Database**: external MySQL 8 by default; optional single-instance database with a
   persistent volume and the backup job.
10. **Smoke test**: bring the stack up with Podman and with kind/k3d in CI or by script and
    check `/health`, `/ready`, login and one signed client request.

## Suggested order

Phase 0 -> Phase 1 -> Phase 2 -> Phase 3 (spike in parallel with Phase 2) -> Phase 4 -> Phase 5.
Phase 6 (container deployment) runs in its own lane: items 1-3 and 5-7 can start at any time; item 4 needs the parent login; the Kubernetes work needs the production image and web tier.
