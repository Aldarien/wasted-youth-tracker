# wyt-service

The Windows service that replaces the AutoHotkey client (backlog P3-6, P3-7). It enrolls the
machine, samples the open windows every `sample_interval_seconds`, posts them to `/v1/rx` with an
Ed25519 request signature, applies the answer to the enforcement state machine in `wyt-core`
and executes the resulting close/kill actions through the adapters in `wyt-platform`.

Status: **walking skeleton (M2) plus the session helper link (P3-8)**. The helper windows (P3-9) are in `wyt-helper`,
there is no installer (P3-12). The offline queue and the limit cache (P3-10) are described below. Without a helper time-low and time-up are only
written to the log.

## Layout

| Module | What |
|---|---|
| `keys`, `store` | Ed25519 key generation (OS RNG), `KeyStore` trait, file store with a `Protector` |
| `win_store` (Windows) | DPAPI `CRYPTPROTECT_LOCAL_MACHINE` protector, admin-only ACL on the data dir |
| `queue` | P3-10: `BlobStore` (file through the `Protector`, in-memory fake), `OfflineQueue` (bounded, ordered, batch + idempotency key persisted before sending); the runner flushes it before each live sample and enforces from `wyt_core::LimitCache` while the server is down (CB-200..CB-216) |
| `enroll` | `/v1/enroll`: token + public key, persists the device id, token never stored or logged |
| `config` | `service.toml` (server URL + device id only) |
| `transport`, `http` | `Transport` trait, `ScriptedTransport` fake, `UreqTransport` (ureq + rustls, OS root store, 10 s connect / 20 s total timeout, no redirects) |
| `api`, `skew` | Signed `enroll` / `config` / `rx` calls, clock-skew correction from `timestamp_out_of_window` |
| `runner` | The loop: `Runner::step`, `Desktop`/`AccountSource`/`Sleeper` traits, standby/resume handling |
| `logging` | Rotating log file `wyt-service.log` (1 MiB, 3 old files) |
| `app` | Wiring of the real adapters, used by `--console` and the service |
| `win_service`, `win_account`, `win_desktop` (Windows) | SCM integration, account SID from the session token, Win32 adapters bundled |
| `pipe`, `hub` | Helper transport traits (`PipeServer`/`Connection`, in-memory fake) and the hub that registers helpers by the OS-reported identity, serves the account to the loop and routes actions to the right helper (P3-8.1, P3-8.3) |
| `sessions` | Pure respawn policy (`Spawner`), session filter and active-session choice (P3-8.5) |
| `win_pipe`, `win_sessions` (Windows) | Named pipe (DACL, no remote clients), `WTSEnumerateSessions` / `WTSQueryUserToken` / `CreateProcessAsUser`, spawner thread |

All logic is behind traits and unit/integration tested on Linux with fakes (`tests/loop.rs`
checks the signatures of a full loop iteration against `docs/api/fixtures/signature-vectors.json`).

## Session helper and IPC (P3-8)

A service in session 0 cannot show anything on the child's desktop, so `wyt-helper` runs in every
user session and the service talks to it over the named pipe `\.\pipe\wyt-helper-v1`
(`wyt-ipc`: length-prefixed, versioned JSON, 64 KiB frame limit).

* **Who is the child?** The service never believes the helper. For every pipe client it reads
  the **session id and the account SID/name from the client's own token**
  (`ImpersonateNamedPipeClient` + `OpenThreadToken` + `GetTokenInformation`, in
  `wyt_platform::win_token`). `Hello.session` / `Hello.account` are only compared with that and a
  mismatch is logged. That verified account is what `/v1/config` and `/v1/rx` carry; a test with
  the fake pipe proves a spoofed account or session in a message changes nothing
  (`hub::tests`, `tests/helper_ui.rs`). Session 0 clients are refused.
* **Which session is tracked.** One account at a time: the console session when a user is on it,
  otherwise the first other active session (`sessions::pick_active`). While no helper is
  connected for it, nothing is sampled (the old direct-token lookup is only used by `--console`).
* **Routing.** `Warn`, `AskClose`, `OfflineNotice` and `Close` go to the helper whose verified
  account is the one just sampled (`ShowWarning`, `ShowTimeUp`, `CloseWindow`); without a helper
  they are only logged, and `Close` falls back to the service's own `WM_CLOSE`. `Kill` and
  `KillProcess` stay in the service. `ShowStatus` and a "dismiss" message for CB-055/CB-056 exist
  in the protocol but nothing sends them yet (P3-9).
* **Launching.** `Spawner` starts `helper_path` (`service.toml`, default `wyt-helper.exe` next to
  the service; keep it in a folder users cannot write to) in every session that has a user and is
  Active, Connected or Disconnected, never in session 0. A dead helper is restarted at once if it
  lived 30 s, otherwise after 2, 4, 8 ... 60 s. A helper whose pipe closes (service restart)
  exits and is replaced by the new service's own.
* **Pipe security.** DACL: SYSTEM and interactive users only, without the right to create pipe
  instances; `PIPE_REJECT_REMOTE_CLIENTS`; first-instance flag against squatting.

Not done / known limits: the service still samples windows itself (session 0 sees none; moving
the enumeration into the helper is a separate step, and until then real enforcement works only in
`--console`); the real dialogs, sounds and status window are P3-9; a helper that does not answer
is not restarted while its process lives; the helper's image path is not verified (a child can
run their own copy of `wyt-helper`, but only ever talks as themselves).

**What needs a real Windows PC** (nothing of the Windows glue was run): see
`../platform/MANUAL-CHECKS.md`, rows HI-1 to HI-15 (pipe DACL and remote refusal, squatting,
helper start in console/RDP/fast-user-switching sessions, helper killed by the child, spoof
attempt, service restart, logoff, bad `helper_path`).

## Files and registry

Directory: `%ProgramData%\WYT\` (override with the `WYT_DATA_DIR` environment variable, used for
development). On Windows `enroll` and the service restrict it to SYSTEM and Administrators (a
protected DACL; inheritance from `%ProgramData%` is blocked).

| File | Content |
|---|---|
| `service.toml` | `server_url` and `device_id`. Nothing secret; unknown keys are rejected. |
| `queue.bin`, `limits.bin` | Unsent samples (titles of what the child had open) and the cache of the last limits, protected like the key. Delete them to forget the backlog; the service recreates them. |
| `device.key` | The 32-byte Ed25519 seed, protected with DPAPI machine scope (Windows). **Development builds on Linux store it unprotected.** |
| `wyt-service.log` (+ `.1` to `.3`) | Log, rotated at 1 MiB |

The service reads and writes **no registry keys** itself. The service registration under
`HKLM\SYSTEM\CurrentControlSet\Services\WytService` is created by `sc create` or, later, the
installer.

## Running against a dev server

1. Start the server (see the repo README), create a device enrollment token in the parent UI.
2. Enroll (the token comes from a file that is deleted afterwards, the `WYT_ENROLL_TOKEN`
   variable, or stdin; it is never an argument and never written anywhere):

   ```powershell
   $env:WYT_DATA_DIR = "$PWD\wyt-dev"
   "<token>" | Set-Content token.txt
   cargo run -p wyt-service -- enroll --server http://localhost:8080 --token-file token.txt
   ```

3. Run in the foreground:

   ```powershell
   $env:WYT_DATA_DIR = "$PWD\wyt-dev"
   cargo run -p wyt-service -- --console
   ```

   `--console` tracks the account that runs the process and logs to the terminal and to the log
   file. Stop it with Ctrl+C. On Linux the same commands work with a fake desktop (one
   "Untitled - Notepad" window) and `WYT_DEV_SID` for the account SID, which is enough to test
   enrollment and signatures against the server.

Use an `https://` server URL outside development. Trust comes from the operating system's root
store, so a private CA installed on the machine works.

### As a service (manual; the MSI in `crates/installer` does this, see `docs/client-installer.md`)

```powershell
sc.exe create WytService binPath= "C:\path\wyt-service.exe" start= auto obj= LocalSystem
sc.exe start WytService
sc.exe stop WytService
```

As a service the tracked account is the user of the helper in the console session, read from the helper's pipe token (see "Session helper and IPC"). Put `wyt-helper.exe` next to `wyt-service.exe`.
Enrollment must run first, as Administrator, with `WYT_DATA_DIR` unset.

## Behavior decisions

* **Failures.** Transport errors, any non-2xx answer (including `device_revoked`, 5xx, 429) and
  a malformed answer all count as a failed request for the offline rule of the spec (two in a
  row and more than `offline_grace_period_seconds` since the last success). The next sample is
  the retry; there is no extra retry loop. `Retry-After` delays the next sample (at most 300 s).
  `timestamp_out_of_window` corrects the signing clock from `error.details.server_time` and is
  repeated once without counting as a failure.
* **Config** is fetched at start and every 5 minutes (30 s after a failure). A failed fetch
  keeps the previous settings and is not an offline signal. A change of grace/kill/offline/warn
  values rebuilds the enforcer (pending doom timers restart with the next sample).
* **Standby/resume.** A power-resume event from the SCM, or a wall-clock jump of more than
  `2 * interval + 60 s` between iterations, calls `Enforcer::on_resume`: offline time is
  measured from the wake-up, so the first failed requests while the network comes back never
  doom anything (`wyt-core` `COVERAGE.md`).
* **`last_error`** carries the last failure message (one line, 300 chars) and is cleared after a
  200.
* **Hostnames** come from the window title heuristic only (`wyt-platform` README); there is no
  address-bar reader yet.
* **Logging** is a rotating file, not the Windows event log: no event source to register.

## Known limits of the skeleton

* A service in session 0 cannot see the user's windows (`EnumWindows` only enumerates the
  service's own desktop). Reliable sampling in service mode needs the session helper (P3-8).
  `--console` run by the logged-on user does see them and is the way to exercise M2 for now.
* If the server accepted an enrollment but the response was lost, a retry fails with
  `token_invalid`; issue a new token and delete `device.key` and `service.toml` first
  (`409 key_already_enrolled` otherwise).
* Ctrl+C in `--console` ends the process abruptly (no graceful stop signal).

## Checks

```sh
# from the repo root; the signer tests read docs/api/fixtures/
MSYS_NO_PATHCONV=1 docker run --rm -v "$(pwd -W):/w" -w /w/client-rs rust:1 sh -c \
  "cargo fmt --all --check && cargo clippy --workspace --all-targets --locked -- -D warnings && cargo test --workspace --locked"

# the cfg(windows) code (DPAPI, ACL, SCM, WTS) type-checks and lints for the Windows target
MSYS_NO_PATHCONV=1 docker run --rm -v "$(pwd -W):/w" -w /w/client-rs rust:1 sh -c \
  "apt-get update -qq && apt-get install -y -qq gcc-mingw-w64-x86-64 && rustup target add x86_64-pc-windows-gnu && cargo clippy --workspace --all-targets --locked --target x86_64-pc-windows-gnu -- -D warnings"
```

(`gcc-mingw-w64` is needed because `ring`, the crypto behind rustls, has a C build script.)
This only proves the Windows code compiles. It was **not executed**.

## Manual verification on a real Windows PC

Everything below was NOT run in the Linux/Docker environment. Use a throwaway machine or VM and a
dev server with a mapped test account.

**Key protection (P3-7.2)**

- [ ] `enroll` as Administrator (no `WYT_DATA_DIR`) creates `C:\ProgramData\WYT\device.key`.
- [ ] `icacls C:\ProgramData\WYT` lists only `NT AUTHORITY\SYSTEM` and `BUILTIN\Administrators`
      with full control (no `Users`, inheritance disabled); the same on `device.key`.
- [ ] A standard user cannot read `device.key` or `service.toml`.
- [ ] `device.key` is 100+ bytes of DPAPI blob, not 32 raw bytes; `Format-Hex` shows no seed
      pattern; copying the file to another machine does not decrypt (machine scope).
- [ ] Running enroll twice refuses ("already enrolled"); the token file is gone after success.

**Enrollment and signing (P3-7.3, P3-6.3), needs the real server**

- [ ] A valid token enrolls: the server lists the device with the machine name, `service.toml`
      has `device_id`, no token anywhere on disk (`findstr /s /m <token> C:\ProgramData\WYT\*`).
- [ ] The same token again: `403 token_invalid`. An expired token: `403 token_expired`.
- [ ] After enrollment, `--console` posts: the server sees `/v1/config` and `/v1/rx` with valid
      signatures (no `bad_signature`, `nonce_replayed`, `timestamp_out_of_window` in its log).
- [ ] Set the PC clock 10 minutes off: the first request is rejected with
      `timestamp_out_of_window`, the client corrects itself and carries on.
- [ ] Revoke the device in the parent UI: the client logs the 401s, keeps retrying, and closes
      windows once two failures and 60 s have passed (spec section 5).
- [ ] HTTPS with a certificate from a private CA installed in "Trusted Root Certification
      Authorities": connects. With an untrusted certificate: fails (log shows the TLS error).
- [ ] Unplug the network or stop the server: requests fail within about 20 s (timeout), the loop
      keeps running; nothing is closed during the first 60 s.

**Service skeleton (P3-6.1)**

- [ ] `sc create` / `sc start`: state Running, runs as LocalSystem, `wyt-service.log` appears
      and rotates (set a tiny limit or fill it) without losing the service.
- [ ] `sc stop`: stops within a couple of seconds, state Stopped, log says "stopped".
- [ ] Reboot with `start= auto`: the service starts without a logged-on user (log shows "no
      interactive account" or nothing to do) and picks up the user after logon.
- [ ] Fast user switching / logoff: no crash, requests stop while nobody is on the console.
- [ ] The account SID and name in `/v1/rx` match `whoami /user` of the logged-on user.

**Sampling and enforcement (P3-6.2, P3-6.4), in `--console` as the logged-on user**

- [ ] Open Notepad and a browser: the server shows both titles; Notepad `process` is
      `notepad.exe`; the log shows the rx interval equal to `sample_interval_seconds`.
- [ ] Change the interval and `warn_seconds` on the server: the client follows within 5 minutes.
- [ ] A limit with 0 s left on Notepad: after `grace_period_seconds` the window gets `WM_CLOSE`;
      with an unsaved-changes prompt it is killed `kill_after_seconds` later.
- [ ] A watched windowless process (`watch_processes`) is reported with its synthetic title.

**Standby/resume (P3-6.5)**

- [ ] Sleep the PC for 10+ minutes with the service running, wake it with Wi-Fi taking a while
      to reconnect: no windows are closed, the log shows "resume from standby detected".
- [ ] Hibernate and resume: same.
- [ ] With the server stopped for real, windows are still closed about 60 s after wake-up (the
      grace period restarts at resume; it does not disappear).
