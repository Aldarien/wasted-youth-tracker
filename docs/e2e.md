# End-to-end walking skeleton (milestone M2)

`e2e/run.sh` proves that the Rust client and the PHP server work together **over real HTTP**,
using the production container image, with everything disposable. It runs on Linux and in Git Bash
on Windows (Docker required) and takes a few minutes (image and client build).

```sh
e2e/run.sh              # KEEP=1 leaves the containers/network up for debugging
                        # E2E_CARGO_CACHE=<volume> reuses a cargo registry volume between runs
```

CI: `.github/workflows/e2e.yml` runs it on pull requests that touch `server/**`, `client-rs/**`,
`docs/api/**` or `e2e/**`.

## What it builds and starts

* The **production** target of `server/Dockerfile` and the `wyt-devclient` binary
  (`client-rs/crates/devclient`, test/dev only, never shipped) built in a `rust:1` container.
* A private Docker network with `mysql:8.0` (throwaway passwords), the app container with the
  deploy hardening (`--read-only`, `--tmpfs /tmp`, `--cap-drop=ALL`, `no-new-privileges`, env from
  `deploy/quadlet/wyt.env.example`, `FORCE_HTTPS=false` because TLS is terminated in front),
  `php bin/migrate.php`, and `nginx-unprivileged` rendering `deploy/nginx/default.conf.template`
  with static assets copied from the image.
* Containers, network, volumes and the image are removed on exit (also on failure). It never
  touches any other database.

## What it asserts (all must pass)

1. Parent web UI (curl, scraped CSRF token and cookie, `AUTH_MODE=proxy`): child `e2e`, app group
   *Games* with the rule `Minecraft`, a *Games* limit mapped to it, budgets (Total 120 min,
   Games 60 min), a device; the one-time enrollment token is shown on the device-added page.
2. `enroll`: device id equals the one from the UI; the server stored the public key and enrollment
   time; the token is burned.
3. Three ticks with scripted windows (game title with a browser URL, an unclassified title, an
   `explorer.exe` window): every `/v1/rx` is 200, account `mapped`, the game window is sent with
   hostname `games.example.org` and counts against the Total and Games limits, the ignored process
   is never reported, no close action while budget remains.
4. Server side: activity rows with the right titles, hostname, child and class; none for the
   ignored process; device *last seen* updated; the dashboard HTML shows the title, the Games
   group and the device; signed `/v1/config` answers 200 with the settings.
5. Negative cases: tampered body -> 401 `bad_signature`; replayed nonce -> first 200, second 401
   `nonce_replayed`; timestamp 1000 s old -> 401 `timestamp_out_of_window`; unsigned -> 401
   `signature_missing`; reused enrollment token -> 403 `token_invalid`; expired token -> 403
   `token_expired`; revoked device -> 401 `device_revoked` on `/v1/config` and `/v1/rx`.
6. Limit effect: Games set to 0 minutes -> the server reports no time left, the client emits
   `ask_close` and, after the grace period (simulated clock), `close` for the game window only;
   the unclassified window is not closed.
7. Parent-only uninstall (P3-12.6): the parent UI shows a one-time code (documented shape, only a
   hash stored); `wyt-devclient uninstall` with a wrong code -> 403 `uninstall_code_invalid`, device
   still active; with the right code -> accepted, the device is revoked and listed as uninstalled,
   the code is burned, the client deleted its key and settings, the audit log has `DeviceUninstalled`
   and never the code; an expired code -> 403 `uninstall_code_expired` and the device keeps working.
8. Several Windows accounts at once (P3-15, `wyt-devclient run --script` with `accounts`): one device,
   three accounts logged on together. One `/v1/rx` per account per tick, each with the account's own
   windows and SID; the first account is mapped to the device's child, the others are `unassigned`
   (rows with their names) and appear in the dashboard card "Unassigned accounts"; nothing is
   recorded for them; `/v1/config` carries `default_limit`. After the parent marks one account
   untracked (UI) and sets `unassigned_daily_minutes` to 0: the untracked account is reported once
   and never closed, the unassigned one is closed by the client (default allowance used up) and the
   mapped one is not. After the parent assigns the guest to a second child (UI): its activity is
   recorded for that child only, and the first child's exhausted limit closes only the first
   account's window while the second child's window of the same group stays open.

## What it does NOT prove

* The Windows service (SCM, session 0, power events), the session helper and its IPC.
* DPAPI key protection and the admin-only ACL (the devclient stores the key unprotected).
* Real window enumeration, closing and killing: windows are scripted (`FakeDesktop`); the client
  only proves it *emits* the right actions.
* Real TLS and the OS root store: plain HTTP inside the Docker network; no reverse proxy in front.
* Real time passing: the clock is real time plus simulated seconds per tick (grace periods are
  crossed without waiting; the total is kept below the server's 300 s window).
* Several real Windows sessions (the devclient scripts one session per account); the Windows rows HI-16..HI-22 cover them. Multiple devices, and the device default child rule,
  covered per side by the unit suites and fixtures.
* The offline cache and queue **are** covered (stop the nginx container, run ticks, restart, flush, replayed key), but
  with the queue file unprotected and a simulated clock; DPAPI and a real outage are manual checks (OF-*).

## Debugging

`KEEP=1 E2E_SUFFIX=dbg e2e/run.sh` keeps the stack (names `wyte2e-*-dbg`); remove it with
`docker rm -f wyte2e-web-dbg wyte2e-php-dbg wyte2e-db-dbg`, then the network, the three volumes
and the image `wyte2e-prod:dbg`. The devclient has its own commands (`client-rs/crates/devclient/README.md`).

Findings of the first run: no server or client bug was revealed; the only surprises were
assumptions in the script (a limit without `minutes_day` budget means 0 seconds left, and
`total_seconds` is the legacy "remaining over all slots" figure, negative once the budget is
overspent).
