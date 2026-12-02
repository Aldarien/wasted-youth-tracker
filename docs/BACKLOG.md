# Backlog

Derived from [IMPROVEMENT-PLAN.md](IMPROVEMENT-PLAN.md). Every subtask is one atomic change:
one commit, one concern, one clear "done" check. Branch naming: one `feature/<name>` per
**task**; subtasks are the commits inside it (gitflow: merge to `develop` with `--no-ff`).

Legend: `T` = task, `T.n` = subtask, `after:` = must be done first. Checks that touch the
database run only against a disposable test DB (never the dev DB).

---

## P0 - Hygiene

### P0-1 PHP constraint and ignores (`feature/hygiene-basics`)
- [x] P0-1.1 Add `"require": {"php": "^8.4"}` to `server/composer.json`; refresh `composer.lock` hash. Done: `composer validate` passes.
- [x] P0-1.2 Add `server/logs/` to `server/.gitignore`. Done: running the app leaves `git status` clean.

### P0-2 Dashboard query tests (`feature/dashboard-tests`)
- [x] P0-2.1 Add in-memory fake `ActivityQueryRepository` for tests. Done: fake implements the interface, PHPStan clean.
- [x] P0-2.2 Test `isLiveNow` threshold (live / just past threshold / never seen).
- [x] P0-2.3 Test per-site seconds are clipped to today and capped at "now".
- [x] P0-2.4 Test per-site `lastSeen` is the max end timestamp per hostname.
- [x] P0-2.5 Regression test: two users in one run, second user's queries use the original `$from` (shadowing bug).
- [x] P0-2.6 Test recent-activity feed: 10-row cap, `time` and `duration` formatting ("less than 1 min").

### P0-3 CI covers frontend (`feature/ci-frontend`)
- [x] P0-3.1 Add a CI step: `npm ci` and `npm run test:frontend` in `server/`.
- [x] P0-3.2 Add a CI step: `npm run build:assets`, then fail if `git diff --exit-code public/assets` is non-empty. Done: stale assets fail the build.

### P0-4 Test gate script (`feature/test-gate`)
- [x] P0-4.1 Write `server/scripts/test-gate.sh`: start disposable MySQL on a private network, wait for health, run PHPStan then PHPUnit, always tear down.
- [x] P0-4.2 Add a PowerShell wrapper `test-gate.ps1` that calls the same containers.
- [x] P0-4.3 Document the gate in `README.md` and state that tests never target the dev DB.

### P0-5 Rewrite `text.md` install docs (`feature/docs-install`)
- [x] P0-5.1 Remove the upstream-only steps (`common/config-sample.php`, shared-host upload, `.htaccess`).
- [x] P0-5.2 Write the Docker + `.env` install and migration steps.
- [ ] P0-5.3 Update the "How it works / status" sections for the current UI (wizard, feed, Sites). Still open: `text.md` says the web UI has no login yet (parent login shipped in P1-1).
- [x] P0-5.4 Add a short client-install placeholder that links to the future Rust installer (P3-14).

---

## P1 - Security (after: P0-4)

### P1-1 Parent accounts and sessions (`feature/parent-auth`)
- P1-1.1 Migration: `parents` table (id, username, password_hash, created_at).
- P1-1.2 `Parent` entity + `ParentRepositoryInterface` + `PdoParentRepository` with tests.
- P1-1.3 `PasswordHasher` wrapper (Argon2id via `password_hash`) with unit test.
- P1-1.4 Session service: start, regenerate id on login, secure cookie flags (HttpOnly, SameSite=Lax, Secure when TLS).
- P1-1.5 `LoginCommand` + handler; failed-login result is generic (no user enumeration).
- P1-1.6 `GET/POST /login` and `POST /logout` actions + Twig login view.
- P1-1.7 `RequireParentSession` middleware on `/` (GET and POST); `/rx`, `/config`, `/health`, `/ready` exempt for now.
- P1-1.8 First-run setup: if no parent exists, show "create the first parent" form (one-time, then disabled).
- P1-1.9 Setting `AUTH_MODE=session|proxy`; `proxy` skips the middleware (current behavior). Test both.

### P1-2 CSRF and rate limiting (after: P1-1)
- P1-2.1 CSRF token service (per-session token, constant-time compare).
- P1-2.2 Twig helper that adds the hidden field; add to every existing POST form.
- P1-2.3 CSRF middleware on `POST /` and `/logout`; test rejection with missing/bad token.
- P1-2.4 Login throttle: migration for attempt log, lockout after N failures per username+IP window, unit test with `FrozenClock`.

### P1-3 TLS and headers (independent)
- P1-3.1 HSTS header when `FORCE_HTTPS=true`; test in `SecurityHeadersMiddleware` tests.
- P1-3.2 Redirect HTTP -> HTTPS in the middleware when forwarded-proto is http and `FORCE_HTTPS=true`.
- P1-3.3 Document Raspberry Pi / LAN setup with a reverse proxy and local CA.

### P1-4 Audit log (after: P1-1)
- P1-4.1 Migration: `audit_log` (id, parent_id, action, subject, detail, created_at).
- P1-4.2 `AuditLogger` port + PDO implementation + test.
- P1-4.3 Record unlock/override changes.
- P1-4.4 Record block/rule/class/limit changes (command bus decorator, one place).
- P1-4.5 Read-only "Activity of parents" view in the UI.

### P1-5 Device enrollment, server side (after: P1-1, P2-1) (`feature/device-enrollment`, done; P1-5.7 earlier)
- P1-5.1 Migration: `devices` (id, name, public_key, created_at, last_seen_at, revoked_at).
- P1-5.2 Migration: `enrollment_tokens` (token_hash, device_id, expires_at, used_at).
- P1-5.3 `Device` entity + repository interface + PDO implementation + tests.
- P1-5.4 `EnrollmentTokenService`: generate (random 32 bytes), store hash only, expire in 24 h; unit tests with `FrozenClock`.
- P1-5.5 "Add device" command + UI form that shows the token once.
- P1-5.6 `POST /v1/enroll`: validate token, store public key, burn token; reject reuse and expiry.
- P1-5.7 `SignatureVerifier` (Ed25519 via sodium): canonical string = method, path, timestamp, nonce, body hash; unit tests with known vectors.
- P1-5.8 Nonce store (migration + repo) and replay rejection within the 5 min window.
- P1-5.9 `DeviceAuthMiddleware` for `/v1/rx` and `/v1/config`; sets the authenticated device on the request.
- P1-5.10 Revoke-device command + UI button; revoked key is rejected.
- P1-5.11 Devices list in the UI (name, last seen, status).

### P1-6 Account mapping (after: P1-5) (`feature/account-mapping`, done; P1-6.7 = P4-4)
- P1-6.1 Migration: `device_accounts` (device_id, windows_sid, windows_name, user_id nullable, mode `tracked|untracked|unassigned`).
- P1-6.2 Entity/repository for device accounts + tests.
- P1-6.3 Resolve the child from (device, SID) in `/v1/rx` and `/v1/config` (via `DeviceAccountService`, not the posted name); tests for tracked, untracked, unassigned.
- P1-6.4 Auto-create an `unassigned` row on first sight of an unknown SID; keep last-seen and name fresh. The interim `devices.default_user_id` is consumed by the first SID that reports (documented in v1.md).
- P1-6.5 UI: map account to a child / mark untracked.
- P1-6.6 Default limit option for unassigned accounts: `global_config` key `unassigned_daily_minutes` (default 30), served as `account.default_limit.daily_seconds` by `/v1/config`; the client enforces it (P3-4).  Client side done in P3-15.4.
- P1-6.7 Dashboard card "Unassigned accounts" (also P4-4).
- P1-6.8 Docs: "one Windows account per child".

---

## P2 - Client API contract

### P2-1 Spec and versioning
- P2-1.1 Write `docs/api/v1.md`: `/v1/enroll`, `/v1/config`, `/v1/rx` request/response JSON, errors, signature headers.
- P2-1.2 Add machine-readable `docs/api/openapi.yaml` matching the spec.
- P2-1.3 Route group `/v1` in `bootstrap/routes.php` (handlers stubbed to current services).

### P2-2 JSON `/v1/rx`
- P2-2.1 `PostRxV1Action`: parse JSON body (UTF-8), validate with explicit errors (400 with code).
- P2-2.2 Map the payload to the existing `RxService::handle` inputs (titles, hostnames, process names, last error).
- P2-2.3 Response as JSON (limits, remaining time, doomed titles) built from the same service result.
- P2-2.4 Integration test: JSON round trip equals the legacy text behavior for the same fixture.

### P2-3 JSON `/v1/config`
- P2-3.1 `GetConfigV1Action` returning client settings as JSON.
- P2-3.2 Move client defaults to server config: `ignore_processes`, `watch_processes`, `grace_period_seconds`, `kill_after_seconds`, `offline_grace_period_seconds`, `warn_seconds` (replaces AHK constant 300).
- P2-3.3 Expose these defaults in the admin UI (read-only first).

### P2-4 Contract tests (`feature/api-contract-fixtures`, done)
- P2-4.1 Shared JSON fixtures under `docs/api/fixtures/` (request, expected response).
- P2-4.2 PHPUnit test replaying fixtures against the v1 actions.
- P2-4.3 Export the same fixtures for the Rust client tests (P3-3.4): `docs/api/fixtures/README.md` (done).

### P2-5 Legacy removal (at the Rust release, after: P3-14)
- P2-5.1 Delete `POST /rx`, `GET /config`, `PostRxAction`, `GetConfigAction`, and their tests.

---

## P3 - Rust client (spec from AHK source; AHK is never run)

### P3-1 Behavior spec (docs only)
- P3-1.1 Read the whole AHK script and write `docs/client-behavior.md`: sampling and window enumeration (`GetAllWindows`).
- P3-1.2 Spec the limit status flow (`DoTheThing`): remaining time, warn, doom.
- P3-1.3 Spec `TerminateWindow` / `TerminateProcess` / `DoomWindow` (title match, close, kill).
- P3-1.4 Spec offline handling (`HandleOffline`) and error reporting (`LogError`, last log line).
- P3-1.5 Spec the GUI/sounds (status window, time-low, time-up) and `ShutdownTime` snippet (#52).
- P3-1.6 Turn each spec line into a numbered test case ID list (`CB-001...`) used by later tasks.

### P3-2 Workspace scaffold (`client-rs/`)
- P3-2.1 Cargo workspace: crates `core` (pure logic), `service`, `helper`, `ipc`, `installer`.
- P3-2.2 CI job: `cargo fmt --check`, `clippy -D warnings`, `cargo test` on windows-latest.
- P3-2.3 `Clock` trait + fake for tests in `core`.

### P3-3 Core: protocol and config
- P3-3.1 Types for `/v1/config` and `/v1/rx` (serde) with unit tests.
- P3-3.2 Request signer (Ed25519, canonical string identical to `SignatureVerifier`) with shared test vectors.
- P3-3.3 Config merge: server config over built-in defaults.
- P3-3.4 Replay the P2-4 fixtures in Rust tests (done: `crates/core/tests/contract_fixtures.rs` reproduces every honest signature byte for byte, serialises typed requests to the fixture bodies and parses every response and error envelope incl. `server_time`; the service crate additionally replays the signature vectors in `tests/loop.rs`).

### P3-4 Core: enforcement state machine (pure, no OS)
- P3-4.1 Doomed-window tracker: "time up" -> grace -> close -> kill transitions (CB tests).
- P3-4.2 Title-match guard: only doom if the title still equals the doomed title.
- P3-4.3 Warning tracker: warn once per limit when remaining <= `warn_seconds`.
- P3-4.4 Ignore/watch process filtering.
- P3-4.5 Offline tracker: single failure tolerated; close all after `offline_grace_period_seconds`.
- P3-4.6 `disable_enforcement` behavior (no actions emitted).

### P3-5 Windows adapters (service side)
- P3-5.1 Enumerate top-level visible windows (title, PID, process name) via `windows-rs`; include the hidden-window decision from the spec.
- P3-5.2 Foreground window + idle time (`GetLastInputInfo`).
- P3-5.3 `WindowCloser` (WM_CLOSE) and `ProcessKiller` implementations behind traits.
- P3-5.4 Watch-process detection for windowless processes.
- P3-5.5 Browser hostname extraction (parity with `hostname` in AHK tab titles; document the method).

### P3-6 Service
- P3-6.1 Windows service skeleton (`windows-service`): start/stop, run as SYSTEM, event-log logging.
- P3-6.2 Main loop: sample every `sample_interval_seconds`, call core, send `/v1/rx`.
- P3-6.3 Request signing with the device key; HTTPS client with timeout and retry rules from the spec.
- P3-6.4 Apply server response: update limits, drive the enforcement state machine, emit actions.
- P3-6.5 Standby/resume handling (single failed request after resume does not count as offline).

### P3-7 Key and storage
- P3-7.1 Generate Ed25519 key on first run.
- P3-7.2 Store the private key SYSTEM-only (DPAPI machine scope); ACL on `%ProgramData%\WYT\`.
- P3-7.3 Enrollment: send token + public key to `/v1/enroll`; persist device id; delete the token.

### P3-8 Session helper and IPC (`feature/client-helper-ipc`, done except Windows verification, see `docs/client-parity.md` HI-*)
- P3-8.1 Named-pipe server in the service with ACL restricted to the interactive user + SYSTEM.
- P3-8.2 Helper process per session (launched at logon): connects, reports the Windows account SID/name (read from the process token).
- P3-8.3 Service reads the account from the session token itself, not from the helper's claim; helper claims are ignored.
- P3-8.4 IPC messages: `ShowWarning`, `ShowTimeUp`, `ShowStatus`, `CloseWindow(hwnd)` with tests over the codec.
- [x] P3-8.7 Window enumeration moved into the session helper (`feature/helper-window-enumeration`): the SYSTEM service in session 0 cannot see user windows, so `ServiceMessage::ListWindows` / `HelperMessage::Windows` (protocol v2) make the helper of each session list its windows (and the focused one); the runner asks the helper(s) of each tracked SID, no helper or a failed request means nothing to enforce (logged once), no fallback to enumerating in session 0. Closes go to the session the window was listed in. Rows HI-22, HI-24..HI-26.
- P3-8.5 Helper auto-restart/launch via the service when a session starts (`WTSQuerySessionInformation` + `CreateProcessAsUser`).

### P3-9 Helper UI (`feature/client-helper-ui`, `feature/helper-show-errors`; done except Windows verification, see `docs/client-parity.md` UI-*; debug mode = `disable-enforcement` file in the data dir, pushed to helpers over IPC)
- P3-9.1 Time-low dialog (parity CB ids).
- P3-9.2 Time-up dialog listing the doomed windows (parity CB ids).
- P3-9.3 Status window with remaining time per limit.
- P3-9.4 Sounds (decide system sounds vs bundled audio, per the AHK TODO).
- P3-9.5 Error/debug window (shown only when `disable_enforcement` is set).

### P3-10 Offline and caching (`feature/client-offline`, done; Windows parts unverified)
- [x] P3-10.1 Encrypted local queue for unsent activity (file store, bounded size). (`crates/service/src/queue.rs`: `BlobStore` trait + in-memory fake, file store through the DPAPI `Protector`, 5760 samples / 4 MiB, oldest dropped first; CB-210..CB-216; DPAPI unverified, see `crates/platform/MANUAL-CHECKS.md` OF-*)
- [x] P3-10.2 Flush the queue in order after reconnect; idempotent keys so the server can dedupe. (batches of the P3-11 format, key saved before sending and reused on retry; e2e: `e2e/run.sh` offline step)
- [x] P3-10.3 Cache limits and the account-to-child mapping; enforce from cache while offline. (`wyt_core::LimitCache`, `Enforcer::on_cached`; CB-200..CB-207; unclassified titles still follow CB-102)

### P3-11 Server: offline batch support (after: P2-2) (`feature/server-batch`, done)
- P3-11.1 Accept batches (`idempotency_key` + `samples[{ts, windows}]`) on `/v1/rx`; reject clock skew over `RX_BATCH_MAX_SKEW_SECONDS` and samples older than `RX_BATCH_MAX_AGE_SECONDS` (`clock_skew`, `sample_too_old`).
- P3-11.2 Idempotency key dedupe: `rx_batches` table (created by `DatabaseInitializer`), claimed in the same transaction as the samples; replay answers 200 with `batch.duplicate`.

### P3-12 Installer (`feature/client-installer`, written and unit tested; the MSI itself is unbuilt/untested, see `docs/client-parity.md` MI-*; design in `docs/client-installer.md`, parent guide `docs/installing-client.md`)
- P3-12.1 `cargo-wix` MSI: installs service + helper, registers the service, autostart, `%ProgramData%` ACLs. (done: `wix/main.wxs`, `scripts/build-msi.ps1`, `.github/workflows/client-msi.yml`; not built on Windows)
- P3-12.2 MSI properties `ENROLL_TOKEN` and `SERVER`; enrollment runs as an immediate action right after `InstallInitialize` (done: `wyt_installer.dll` action `WytEnroll`, token hidden and never in a deferred action's data or a log, idempotent, rolled back by `WytUndoEnroll`)
- P3-12.3 Parent-only uninstall (requires a server-issued uninstall code; document the offline case). (done: `UNINSTALL_CODE`, `wyt_service::uninstall`; offline = refused by design; server side P3-12.6)
- P3-12.4 Code signing in CI (secret in the CI vault; the server never holds the key). (done: `sign.ps1`, secrets `WINDOWS_SIGN_PFX_BASE64`/`_PASSWORD`; unsigned builds are labelled)
- P3-12.5 Upgrade path: in-place MSI upgrade keeps the key and device id. (done by design: `MajorUpgrade`, no component owns `%ProgramData%\WYT`; verify with MI-10)
- P3-12.6 Server: `POST /devices/{id}/uninstall-code` (parent session + CSRF, audited, button in the devices list, hashed single-use 30 min code) and the device-signed `POST /v1/uninstall` (consumes the code, revokes the device, five wrong guesses burn it). Done: `docs/api/v1.md` 4.4, OpenAPI, shared fixture `uninstall.json` (PHP and Rust replay), unit/integration tests, `e2e/run.sh` step with `wyt-devclient uninstall`.
- P3-12.7 Friendly install and uninstall for parents (done, unbuilt): WixUI wizard `WytUI` (server + token page with checks and `/health`, final page with next steps and dashboard link, uninstall-code page also for Apps and features), plain-language errors for wrong/used/expired token, clock skew, unreachable server, bad/expired uninstall code, no admin rights (`friendly.rs`), "Add device" page shows the server address and the silent `msiexec` line; `scripts/check-wix.py` static check; rows MI-25..MI-40. Decision and bootstrapper comparison in `docs/client-installer.md`.
- P3-12.8 After the first Windows run: fix what MI-25..MI-40 show (stock dialog ids, Apps and features path, `/health` blocking time); consider a dedicated `FatalError` text so "ended prematurely" is not the last thing a parent reads.

### P3-13 One-click bootstrapper (optional, after: P3-12)
- P3-13.1 Tiny signed bootstrapper that reads the token from the Authenticode unsigned-attribute area.
- P3-13.2 Server endpoint `GET /devices/{id}/installer`: copies the signed bootstrapper and writes the token into the attribute area; test that the signature still validates.
- P3-13.3 "Download installer" button in the UI.

### P3-14 Parity sign-off and AHK retirement (after: P3-1 to P3-12)
- P3-14.1 Manual checklist on a real Windows PC, recorded in `docs/client-parity.md` (partly automated, P3-14.6). (Checklist assembled there, 124 rows plus a CB coverage map and sign-off table; it has not been run yet. `ShutdownTime` CB-160..165 has no manual row: decide in section 8.)
- P3-14.2 Fix gaps found; re-run only failed rows.
- P3-14.3 Delete `client/` (AHK script, `wasted.ini.example`, `snippets/`).
- P3-14.4 Remove the legacy endpoints (P2-5).
- P3-14.5 Update `text.md` client install section for the MSI (P0-5.4).
- [x] P3-14.6 Automate what a hosted Windows runner can show (`feature/windows-checks`): `.github/workflows/windows-checks.yml` reuses `client-msi.yml`, test-only mock of the v1 API `client-rs/crates/mockserver` (fixture replay on Linux), scripts `client-rs/ci/*.ps1` with per-row `ID PASS|FAIL|SKIP` output, job summary, `merge-results.ps1` fills the checklist. Rows automated: see "Automated checks (CI)" in `docs/client-parity.md` (MI-1..6, 8..12, 14..18, 22..25, 34, SV-1..9, 14, HI-1, 3, OF-1..3, 7; several partial). Written without Windows or GitHub access: never run.
- [x] P3-14.7 `docs/windows-test-vm.md`: Hyper-V recipe (users, RDP, checkpoints, reaching the dev server, TLS, notes per row) and the Windows Sandbox variant, with the limits of each.
- [ ] P3-14.8 Run `Windows checks` on GitHub (first run is expected to need fixes: `build-msi.ps1 -InstallVersion`, `Get-Acl` on the pipe, `Start-Process -Credential`, window visible to the console run, MSI log wording), fix the scripts or the client, paste the merged checklist into `docs/client-parity.md`.
- [x] P3-14.10 First real run of `Windows checks` triaged (16 FAIL rows): script bugs fixed (MI-1/10/12 `Get-MsiProperty` array, SV-2/14, MI-4/5 strict-mode `.Count`, HI-1 pipe busy retry, OF-2 locked-down data folder, OF-7 wording); product defects fixed: `device.key` written before the server accepted the token (SV-7, MI-4; enrollment now saves the key only after success), `%ProgramData%\WYT` kept inherited Users/CREATOR OWNER rights (MI-24, MI-5; `util:PermissionEx` replaced by the `WytSecureDataDir` custom action).
- [x] P3-14.11 Secrets in the verbose msiexec log (MI-6, MI-11, MI-15, MI-16): the real run showed that Windows Installer logs the `CustomActionData` of deferred actions in clear text despite `Hidden='yes'`. Fixed by design (not built or run on Windows): `WytEnroll` and `WytAuthorizeUninstall` are now immediate actions that read the hidden properties with `MsiGetProperty`, a data-less rollback action `WytUndoEnroll` removes `device.key` and `service.toml` when a later step fails, and `check-wix.py` fails if a secret is copied into any value. Rationale and the start modes (UAC, `/qn`, standard user) in `docs/client-installer.md` "Secrets never enter CustomActionData". Confirm with MI-6, MI-11, MI-15, MI-16, MI-41 to MI-43.
- [ ] P3-14.9 Do the remaining manual rows on the Hyper-V VM (`docs/windows-test-vm.md`) and re-check a few CI results there; standby rows (SV-22..24, OF-9) need a physical PC.

### P3-15 Track every Windows account at once (`feature/multi-account`; done except Windows verification, see `docs/client-parity.md` HI-10..HI-22; design in `docs/client-behavior.md` 8.9, CB-300..CB-315)
- [x] P3-15.1 One enforcement state, settings and `/v1/rx` per SID; the SID is the OS-verified one of the pipe client (P3-8.3). Dialogs and window closing only to that account's helper. (`Runner`, `HelperHub::accounts`)
- [x] P3-15.2 Windows and watched processes per Terminal-services session (`WindowEnumerator::windows_in_sessions`, `ProcessInfo::session`); several sessions of one SID are one account.
- [x] P3-15.3 Accounts appear and disappear with logon/logoff; disconnected sessions are followed only while they have windows.
- [x] P3-15.4 Untracked accounts are reported once and never closed; `unassigned` accounts get the server default allowance, enforced by the client (`default_limit`, per local day, kept across restarts). This is the client half of P1-6.6.
- [x] P3-15.5 Offline queue: one batch per account even when samples interleave.
- [x] P3-15.6 Dev client `--script` with `accounts` (logon, logoff, disconnect); `e2e/run.sh` step with three accounts (mapped, unassigned then assigned through the UI, untracked). No server gap found: no server change.
- [x] P3-15.7 Docs: `client-behavior.md` 8.9, `client-parity.md` (HI-10..HI-12 rewritten, HI-16..HI-22 added), `installing-client.md` (shared computers).
- [ ] P3-15.8 Run HI-10..HI-26 on a real Windows PC. HI-22 and HI-24..HI-26 check the helper-based window enumeration (P3-8.7).

---

## P4 - Parent experience (after: P1-6)

### P4-1 Weekly report (`feature/report-alerts`, done)
- P4-1.1 Report query: time per class and top sites per child for the last 7 days.  Done: `WeeklyReportQuery`; overlapping windows are counted once.
- P4-1.2 HTML report view in the UI.  Done: `GET /report`.
- P4-1.3 Email sender port + SMTP implementation + config.  Done: `EmailSender` port, `SmtpEmailSender`, `SMTP_*`/`MAIL_*` (with `*_FILE`).
- P4-1.4 Scheduled command (`bin/send-weekly-report.php`) + docs for cron.  Done: weekly Quadlet timer and CronJob, see `docs/operations.md`.

### P4-2 Alerts (`feature/report-alerts`, done)
- P4-2.1 Alert rule model (limit reached, device offline > N min, unclassified spike).  Done: `alerts` table, `AlertRules` in the global config.
- P4-2.2 Evaluate rules in a command run on each `/v1/rx`.  Done: `EvaluateAlertsCommand`; idempotent by condition key; no email work in the request.
- P4-2.3 Notification channel: in-UI banner first.  Done: banner on `/` and `/alerts` (dismiss, edit rules).
- P4-2.4 Notification channel: email.  Done: `bin/evaluate-alerts.php` sends a digest.

- [x] P4-2.5 Notification channel: ntfy push.  Done: `NTFY_*` settings, `PushSender` port + `NtfyPushSender`, per-channel `alerts.pushed_at`, `AlertNtfyDispatcher` (max 10 per run + summary), `bin/test-notification.php`, Quadlet drop-in `ntfy.conf.example`.

### P4-3 Charts and export (`feature/charts-suggestions`, done)
- P4-3.1 Daily time per child query (30 days).
- P4-3.2 Trend chart in the UI.
- P4-3.3 Side-by-side children comparison.
- P4-3.4 CSV export of activity history.

### P4-4 Unassigned accounts prompt (= P1-6.7, done in `feature/account-mapping`)

### P4-5 Rule suggestions (`feature/charts-suggestions`, done)
- P4-5.1 Suggest a regex from the most common unclassified titles.
- P4-5.2 One-click "create rule from suggestion" using the existing flow.

### P4-6 Mobile pass
- [x] P4-6.1 Audit the dashboard at 375 px; list breakages.
- [x] P4-6.2 Fix cards and tables; add a frontend test where practical.

### P-new Windows client download from the app
- [x] P-new.1 Parents download the MSI from the devices tab: `CLIENT_MSI_DIR` (off when empty), `GET /downloads/windows-client` (parent session, audited, streamed, listing-only so no traversal), newest version by file name, SHA-256 cached by path+mtime+size, "unsigned" hint; Quadlet read-only volume, optional Kustomize component `client-msi`; docs in `deploy/quadlet/README.md`, `docs/operations.md`, `docs/installing-client.md`. The server never fetches, builds or signs the installer.

---

## P5 - Operations

### P5-1 Metrics
- [x] P5-1.1 `/metrics` endpoint (requests, errors, DB errors) behind auth or a token. (Prometheus text, bearer `METRICS_TOKEN`/`_FILE`, 404 when unset; DB-backed counters shared by replicas, nginx listener 9145; docs/operations.md "Metrics")
- [x] P5-1.2 Client last-seen lag gauge per device. (`wyt_device_last_seen_lag_seconds{device}`)

### P5-2 Backup/restore
- P5-2.1 `bin/backup.sh` (mysqldump with timestamp).
- P5-2.2 `bin/restore.sh` + a documented restore drill run against a disposable DB.

### P5-3 Retention in the UI
- P5-3.1 Expose the retention (pruning) settings in the admin UI.
- P5-3.2 Show next/last prune results.

### P5-4 Release process
- P5-4.1 Docs for `release/<version>`: squash, tag, merge back (per the gitflow notes).
- P5-4.2 CI job to build and publish a Docker image on tags.
- [x] P5-4.6 wyt-deploy: chosen folders (units, timers, config, client, tool; the units keep their %E/%h references and the tool warns when a folder differs), generated drop-ins (`requires_mounts_for`, `overrides`) and a `wyt.env` editor, optionally one settings file per context with `--split-env` (validated keys, secrets via Podman secrets, `--set`/`--env-show`); tests in `deploy/test-wyt-deploy.py` (92 checks), curses screens smoke-tested in a pty.
- [x] P5-4.5 `deploy/wyt-deploy.py` + `deploy/manifest.json`: terminal UI run on the server that fetches a release's deployment files from GitHub and places them (diff, backups, conflicts never overwritten, create-only for wyt.env); tested against a stub GitHub, curses screen smoke-tested in a pty, never run against GitHub itself.
- [x] P5-4.4 Host unit that fetches the MSI from the private release into `CLIENT_MSI_DIR` (`deploy/quadlet/wyt-fetch-client.*`, `fetch-client.py`, token as a Podman secret, checksum verified; tested against a stub, never against GitHub).
- [x] P5-4.3 CI job to attach the MSI to the release: the `release` job of `release.yml` (one `vX.Y.Z` tag builds the image and the MSI and creates the Release) (MSI + sha256, notes from CHANGELOG.md; unsigned labelled). Never run yet.


---

## P6 - Container deployment (Podman Quadlets and Kubernetes)

Prerequisites: P6-1 to P6-3 and P6-5 to P6-7 are independent of the client work; P6-4 needs P1-1
(sessions); P6-8 needs P6-1 and P6-2.

### P6-1 Production image (`feature/prod-image`) (done; verified in Docker, see docs/operations.md)
- P6-1.1 Multi-stage `server/Dockerfile`: build stage runs `composer install --no-dev --optimize-autoloader` and `npm ci && npm run build:assets`.
- P6-1.2 Runtime stage: copy only `src/`, `bootstrap/`, `bin/`, `public/`, `resources/views`, `vendor/`; create an unprivileged user (fixed UID) and `USER` it.
- P6-1.3 Keep the development flow working: compose override or a `dev` target that still mounts `.:/app`.
- P6-1.4 Add `.dockerignore` (vendor, node_modules, logs, `.env`, tests, `.git`).
- P6-1.5 Fix `.github/workflows/docker-image.yml` to build the production target; add a CI step that runs the image and calls `/health`.
- P6-1.6 Add a check that the image contains the app (for example `php -l` on the entry point, or `php bin/migrate.php --check`).

### P6-2 Web tier (`feature/web-tier`)
- P6-2.1 Production `nginx.conf` (no `sendfile off`, long cache for fingerprinted assets, `fastcgi_pass` to a configurable upstream).
- P6-2.2 Nginx image with `public/` baked in: replaced by the stock nginx-unprivileged (port 8080) plus the assets copied from the app image into a shared volume; no second image.
- P6-2.3 Probes: `/health` and `/ready` are both passed to PHP (`/health` does not touch the database).
- P6-2.4 Decide and document single-container (php-fpm + nginx under a supervisor) versus two containers; implement the chosen default.

### P6-3 Runtime hardening (`feature/runtime-hardening`)
- P6-3.1 Make the Twig/cache and file-log paths configurable and default to `/tmp`; verify the app runs with a read-only root filesystem.
- P6-3.2 `LOG_STDERR=true` and an empty `LOG_DIRECTORY` (or tmpfs) in the container defaults.
- P6-3.3 Document dropped capabilities, `no-new-privileges`, resource limits.
- P6-3.4 `StartupHealthCheck` reports a clear error when a required directory is not writable.

### P6-4 Stateless replicas (after: P1-1)
- P6-4.1 Migration: `sessions` table.
- P6-4.2 `DatabaseSessionHandler` (`SessionHandlerInterface`) with tests.
- P6-4.3 `SESSION_DRIVER=file|database`; default `database` in the production image.
- P6-4.4 Garbage collection of expired sessions (reuse the prune command).

### P6-5 Config and secrets
- P6-5.1 Support `*_FILE` variants for secrets (`DB_PASS_FILE`) in `EnvironmentConfig`, with tests.
- P6-5.2 Document Podman secrets and Kubernetes Secrets for each variable.
- P6-5.3 Fail fast with a clear message on missing required settings (already partly in `checkRequirements`).

### P6-6 One-shot jobs
- P6-6.1 Make `bin/migrate.php` idempotent and exit non-zero on failure; add a `--check` mode.
- P6-6.2 CLI entry for prune (`bin/prune.php`), calling the same services as `PruneCommand`; also deletes expired sessions.
- P6-6.3 Backup job container: `mysqldump` client image wrapping `bin/backup.sh`.
- P6-6.4 Document schedules (daily prune, daily backup, weekly report once P4-1 exists).

### P6-7 Podman Quadlets (`feature/quadlets`)  (files written in `deploy/quadlet/`; not run on a Podman host yet; needs the P6-1 image)
- P6-7.1 `deploy/quadlet/wyt.network` and `*.volume` units.
- P6-7.2 `wyt-app.container`, `wyt-web.container` (or a combined unit) with env files, secrets, health checks, read-only rootfs.
- P6-7.3 `wyt-db.container` (optional) with volume and health check.
- P6-7.4 `wyt-migrate.service` ordered before the app (`ExecStartPre` or `Type=oneshot`).
- P6-7.5 `wyt-prune.timer`/`.service` and `wyt-backup.timer`/`.service`.
- P6-7.6 `deploy/quadlet/README.md`: rootless install, `loginctl enable-linger`, `systemctl --user daemon-reload`, upgrade and rollback.

### P6-8 Kubernetes (`feature/k8s`)  (after: P6-1, P6-2)  (manifests written in `deploy/k8s/`, rendered with kustomize and checked with kubeconform; not deployed; Kustomize chosen over Helm; DB StatefulSet only in the dev overlay)
- P6-8.1 `deploy/k8s/base`: Deployment (app + web), Service, ConfigMap, Secret example.
- P6-8.2 Probes (`/health`, `/ready`), resources, `securityContext` (non-root, read-only rootfs, drop capabilities).
- P6-8.3 Ingress with TLS and `X-Forwarded-Proto`; `FORCE_HTTPS=true`.
- P6-8.4 Migration `Job` (Helm hook or Kustomize ordering) and CronJobs for prune and backup.
- P6-8.5 Optional database StatefulSet with PVC (off by default; external MySQL recommended).
- P6-8.6 `deploy/k8s/overlays/{dev,prod}` (Kustomize; decided). A Helm chart is planned but not implemented, to be done only if wanted later.
- P6-8.7 `deploy/k8s/README.md`.

### P6-9 Deployment smoke tests (after: P6-7, P6-8)
- P6-9.1 Script that starts the Quadlet stack under rootless Podman on a clean machine or VM and checks `/health`, `/ready`.
- P6-9.2 Script that deploys the base manifests into kind/k3d and runs the same checks.
- P6-9.3 Extend the check with login (P1-1) and one signed `/v1/rx` request (P1-5).
- P6-9.4 CI job running P6-9.2 on tags.

---

## Execution plan (parallel lanes and critical path)

### Critical path (longest dependency chain, so it sets the finish date)

`P3-1 spec` -> `P3-4 enforcement core` -> `P3-6 service` -> `P3-8 session helper + IPC`
-> `P3-9 helper UI` / `P3-12 installer` -> `P3-14 parity sign-off + AHK retirement` -> `P2-5`.

Everything else either feeds this chain (P2-1, P1-5, P3-3, P3-5, P3-7, P3-11) or runs beside it.
Anything on the critical path starts on day 1; anything off it is used to fill idle time.

### Dependency corrections found while scheduling

- **P4 mostly does not depend on P1-6.** Only P4-4 (unassigned prompt) and the device parts of
  P4-2/P5-1.2 need devices. P4-1, P4-3, P4-5, P4-6 can start right after P0.
- **P1-5.7 (signature verifier + test vectors) is an early dependency of P3-3.2.** Pull it out
  of P1-5 and do it right after P2-1.1 so the Rust signer can be tested against it.
- **P3-4 (state machine) and P3-5 (adapters) need only the spec and the scaffold**, not the server.
- **P1-2.2 (CSRF field in every form) touches every Twig form.** Schedule it before the UI-heavy
  tasks (P4-1, P4-3, P4-5, P4-6, P1-6.5) to avoid merge conflicts in `index.twig`.

### Lanes (one person or agent each; lanes touch different files)

| Lane | Focus | Files mostly touched |
|------|-------|----------------------|
| A | Rust client | `client-rs/**`, `docs/client-*.md` |
| B | Server platform: API, auth, devices | `server/src/**`, migrations, `docs/api/**` |
| C | Parent UX, ops, docs, hardening | `server/resources/**`, `bin/**`, CI, README |

### Waves

A wave starts when its listed dependencies are merged; items inside one wave run in parallel.

| Wave | Lane A (critical) | Lane B | Lane C |
|------|-------------------|--------|--------|
| 0 | P3-1 spec, P3-2 scaffold | P2-1 API spec, P0-1, P0-2 | P0-3, P0-4, P0-5, P1-3 |
| 1 | P3-4 enforcement core | P1-5.7 verifier + vectors, P2-2 JSON rx, P2-3 JSON config, P1-1 parent auth | P5-2 backup, P5-3 retention, P5-4.1-4.2 release docs/Docker |
| 2 | P3-3 protocol (needs P1-5.7), P3-5 adapters | P2-4 contract fixtures, P1-5 rest (enrollment, nonces, revoke) | P1-2 CSRF/throttle, P1-4 audit log |
| 3 | P3-6 service, P3-7 key + enroll | P1-6 account mapping, P3-11 batch/idempotency | P4-1 weekly report, P4-3 charts/export, P4-5 rule suggestions |
| 4 | P3-8 helper + IPC, P3-10 offline queue | (free: support Lane A integration) | P4-2 alerts, P4-4 unassigned prompt, P5-1 metrics |
| 5 | P3-9 helper UI, P3-12 installer | (free) | P4-6 mobile pass |
| 6 | P3-14 parity sign-off, AHK deleted | P2-5 legacy removal | P5-4.3 attach MSI to release |
| optional | P3-13 one-click bootstrapper | | |

### Milestones

1. **M1 - Server ready for clients** (end of wave 2): signed `/v1/rx` and `/v1/config`, enrollment,
   revocation, contract fixtures green.
2. **M2 - Walking skeleton** (wave 3): the Rust service enrolls, signs and posts one real sample
   to the server, with no UI and no enforcement. Proves the whole path early; catch signature
   and encoding mismatches before the UI work piles on.
   **Verified on Linux/Docker (`e2e/run.sh`, `docs/e2e.md`):** enroll, signed config and rx, activity recorded for the right child with hostnames, last seen, limits and the doomed-window close action, and the negative cases (tampered, replay, stale, reused/expired token, revoked) against the production image over HTTP. **Not verified:** Windows service/SCM, DPAPI, real window APIs, real TLS.
3. **M3 - Enforcement works** (wave 4): service closes and kills windows from the state machine
   on a real PC; offline cache works.
4. **M4 - Shippable** (wave 6): MSI installs on a clean PC, parity checklist passed, `client/` removed.

### What to defer to shorten the path

- P3-13 (bootstrapper) is optional and needs a signing flow; the `msiexec ENROLL_TOKEN=` command
  from P3-12.2 is enough for M4.
- P4-2 email alerts, P4-3.3 comparison view, P5-1 metrics: ship after M4.
- P1-4 audit log and P1-2.4 login throttle can slip one wave without delaying the client.

### Parallel-work rules

- One writer per file set: Lane A never edits `server/`; Lane B owns migrations (number them to avoid
  collisions); Lane C owns `index.twig` and CSS, so Lane B's UI hooks (P1-5.5, P1-6.5) go through Lane C
  or are scheduled after P1-2.
- Each task is one `feature/<name>` branch off `develop`; merge `--no-ff`; rebase on `develop`
  before merging so wave N+1 starts from a clean base.
- DB-touching tests run only through `scripts/test-gate.sh` (P0-4); land P0-4 in wave 0.

### Lane D - Deployment (P6)

Runs beside lanes A-C and never blocks the client path.

| When | Tasks |
|------|-------|
| Any time (no dependencies) | P6-1 production image, P6-2 web tier, P6-3 runtime hardening, P6-5 `*_FILE` secrets, P6-6 one-shot jobs |
| After parent auth (P1-1) | P6-4 database sessions |
| After P6-1 and P6-2 | P6-7 Podman Quadlets, P6-8 Kubernetes (these two are independent of each other) |
| Last | P6-9 smoke tests (also needs P1-5 for the signed-request check) |

Note: P5-4.2 (image publish workflow) currently builds an image without the application code;
P6-1.5 corrects it. Do not tag a release before P6-1 is merged.
