# Client parity sign-off (P3-14.1)

One place to run, on a real Windows PC, everything the Linux/Docker checks could not prove. The
Rust client is judged against the AHK behaviour spec ([client-behavior.md](client-behavior.md),
cases `CB-nnn`); the AHK script itself is never installed or run.

These tables used to live in `client-rs/crates/platform/MANUAL-CHECKS.md`,
`client-rs/crates/installer/MANUAL-CHECKS.md` and `client-rs/crates/service/README.md`. They now
live only here (those files point to this one), so the row ids (WE, FG, CL, PK, WP, HN, SV, HI, UI,
OF, MI) used in the code, the backlog and the READMEs are unchanged.

## How to run it

1. Use a clean Windows 10/11 VM with a snapshot (take one before section 7, the installer). The step-by-step recipe (Hyper-V, users, RDP, checkpoints, reaching the dev server) is [windows-test-vm.md](windows-test-vm.md). Rows marked as automated in "Automated checks (CI)" below have already been run by `windows-checks.yml`; run them by hand only to double-check or when the CI result is a FAIL or "partial".
2. Get the Windows binaries from the `client-rs` workflow artifacts
   (`.github/workflows/client-rs.yml`, `client-msi.yml`) or build them locally with
   `cargo build --release --target x86_64-pc-windows-msvc`. Record which CI run or commit you used.
3. Start a dev server (see the README) with a parent account, two children, one enrollment token per
   install, and Windows-account mappings for a child and a parent/admin account (rows SV, HI, OF).
4. Work through the sections in order. Sections 1-2 need only binaries; 3-6 need the service
   installed as in `client-rs/crates/service/README.md`; 7 needs the MSI.
5. Fill the last column of every row: `PASS`, `FAIL` + issue note, or `N/A` + reason. Write the
   Windows build (`winver`) in each section's header line.
6. **Re-run only failed rows** after fixes (P3-14.2) and keep the old result in the notes.
7. Sign off with the table at the end. Only when it is complete may `client/` (the AHK client) be
   deleted and the legacy endpoints removed (P3-14.3 to P3-14.5, P2-5).

Anything you decide differently from the AHK behaviour goes into section 8 with its `CB-nnn`.

## Automated checks (CI)

`.github/workflows/windows-checks.yml` (`workflow_dispatch`, and on pull requests that touch
`client-rs/`) runs every row that a hosted `windows-latest` runner can show. It reuses
`client-msi.yml` through `workflow_call`, so the MSI under test is the one the normal build makes
(plus two newer versions for the upgrade rows, built with `build-msi.ps1 -InstallVersion`). The
scripts are in `client-rs/ci/`; every one prints one line per row, `MI-4 PASS`,
`MI-4 FAIL <reason>` or `MI-4 SKIP <reason>`, appends it to `ci-results/results.txt`, writes a table to the
job summary and uploads everything as the artifact `windows-checks-results`. The same artifact
holds `client-parity-merged.md`: this file with the Result column filled in by
`client-rs/ci/merge-results.ps1` (paste it back, or run the script yourself on a results file,
`-WhatIf` to preview). A `SKIP partial: ...` line means the automated part passed and a human
finishes the row; it is written as `CI partial (...)` and is **not** a sign-off. A human entry
in a Result cell is never overwritten.

Every row can still be run by hand exactly as written below. [windows-test-vm.md](windows-test-vm.md)
is the recipe for the rest (and for re-checking a CI result on a real VM).

**Which server.** The runner is Windows: it cannot run the Linux containers of the PHP server, and a
second job could not be reached from it. The pipeline therefore uses `wyt-mockserver`
(`client-rs/crates/mockserver`), a test-only mock of the v1 API (enroll, config, rx incl. offline
batches, uninstall-code redeem, `/health`) with the real signature rules of `docs/api/v1.md` 3.3
in that order. It is replayed against the shared fixtures `docs/api/fixtures/{enroll,config,rx,uninstall}.json`
(and the shape/idempotency cases of `rx-batch.json`) and against the real `wyt-core` signer in its
tests on Linux, which is what keeps it honest. It is **not** the server: one fake child with one
limit, no database, no parent UI, no clock-skew/age rules for batches. A server behaviour that the
contract fixtures do not pin down can differ; `server.yml` and `e2e.yml` remain the checks of the PHP
side.

**What the runner cannot show**, however green it is: windows, focus, input idle time and dialogs
(no interactive desktop), anything with two logon sessions (fast user switching, RDP, helper
per session, the HI-4 to HI-22 group), reboot, standby and hibernate, the Windows root store and a
private CA (the mock speaks plain HTTP), a signed MSI, Defender and SmartScreen on a fresh PC,
Apps and features, the wizard UI, and the UAC prompt. The service runs as SYSTEM in session 0
there with no helper, so signed requests are exercised through `wyt-service --console` (SV-8) and
not through the installed service (MI-3 is therefore partial). A result is also only as good as the
runner image of that day; the label in the Result column carries the run id and image version.

| Rows | Script | Automated | Left for a human |
|---|---|---|---|
| SV-1, SV-2, SV-5, SV-6, SV-7, SV-8, SV-9, SV-14 | `service-checks.ps1`, `msi-checks.ps1` | fully (SV-9 skews the *server's* clock 10 minutes instead of the PC's: same protocol effect) | |
| SV-3 | `service-checks.ps1` | fully, SKIP if the runner refuses to start a process as a new local user | |
| SV-4 | `service-checks.ps1` | DPAPI shape, machine-scope open, 32-byte seed not in clear | "does not decrypt on another machine" |
| SV-10 | `service-checks.ps1` | revoked: 401s, keeps retrying | closing windows after 2 failures and 60 s |
| SV-12 | `service-checks.ps1` | timeout, loop keeps running (mock `hang`) | nothing closed in the first 60 s |
| SV-13 | `msi-checks.ps1` | Running as LocalSystem, log created | log rotation (unit tested) |
| HI-1, HI-3, HI-23 | `msi-checks.ps1` | pipe DACL from the line "helper pipe DACL: ..." the service logs from its own pipe handle (no client connect: `Get-Acl` on the pipe answered ERROR_PIPE_BUSY on the runner), squatting refused, two clients at once and connect-and-close does not wedge the pipe | |
| OF-1 | `service-checks.ps1` | title in the decrypted queue (positive control) and in neither file as stored; SKIP when the runner shows no window to the console run | |
| OF-2 | `service-checks.ps1` | ACL and standard-user denial | |
| OF-3 | `service-checks.ps1` | flush after a 40 s outage, "sent N queued sample(s)" | 5-minute outage, dashboard times |
| OF-7 | `service-checks.ps1` | corrupt files, log lines, service keeps running | |
| MI-1, MI-25 | `msi-checks.ps1` | the pipeline built the MSI with the UI extension; `check-wix.py` | |
| MI-2, MI-4, MI-5, MI-6, MI-8, MI-9, MI-10, MI-11, MI-12, MI-14, MI-15, MI-16, MI-17, MI-18, MI-22, MI-23, MI-24, MI-34 | `msi-checks.ps1` | fully, via `msiexec /qn` (MI-14 and MI-16 only the command-line side; MI-9 restores `service.toml` after the removal because MI-15 deletes it; MI-15 does not re-use the code) | |
| MI-3 | `msi-checks.ps1` | install, `service.toml`, DPAPI key, Running, device listed | signed `/v1/config` calls of the installed service |
| MI-20 | `msi-checks.ps1` | when the MSI is signed | unsigned CI build: SKIP |

Everything else is SKIP in the results with the reason (desktop, second session, reboot, standby,
wizard) so the artifact accounts for every row id.

## 1. Windows adapters (P3-5): windows, input, close, kill, watched processes

Windows build: ____________

> **CI:** nothing in this section is automated (no interactive desktop on a hosted runner).

Nothing here could be run in Docker: Linux only type-checks and lints the Windows code. Run with a small test binary or the service.

| # | Adapter | CB ids | Steps | Expected | Result (pass/fail, Windows version, notes) |
|---|---|---|---|---|---|
| WE-1 | `Win32Windows::windows` | CB-020, CB-024 | Open Notepad and Calculator; enumerate | Both titles with `notepad.exe` / calculator process image (Calculator on Win11 must show the real app process, not only `ApplicationFrameHost.exe`; note what you see) |  |
| WE-2 | `Win32Windows::windows` | CB-024, CB-027 | In Notepad open File > Open (owned dialog) | Dialog collapses into the Notepad window id/title; process is the dialog's process |  |
| WE-3 | `Win32Windows::windows` | CB-023 | Minimise a window; move one to another virtual desktop | Both are still listed |  |
| WE-4 | `Win32Windows` + `HiddenPolicy::RealHidden` | CB-023, T2 | Compare VisibleOnly vs RealHidden lists | VisibleOnly has no IME/helper windows; list RealHidden extras and decide if any is a real app |  |
| WE-5 | `Win32Windows::windows` | CB-021 | Enumerate with Explorer open | Windows with empty titles are returned (core drops them); `explorer.exe` listed here, filtered by core |  |
| FG-1 | `Win32Input::foreground` | - | Focus Notepad; call; lock the screen (Win+L) and call from a service/SYSTEM context | Notepad id/title/pid/process; `None` or no panic when locked |  |
| FG-2 | `Win32Input::idle_for` | - | Do not touch the PC for 20 s; call | About 20 s (+/- 1 s); resets to ~0 after moving the mouse; check from a SYSTEM service too (session 0 may read 0 or stale: record result) |  |
| CL-1 | `Win32Control` as `WindowCloser` | CB-086 | Notepad with no text; `close(id, title)` | `Posted`; Notepad closes |  |
| CL-2 | `WindowCloser` | CB-086/087 | Notepad with unsaved text; `close` | `Posted`; "Save?" prompt appears, window stays |  |
| CL-3 | `WindowCloser` | CB-088, CB-090 | Call with a title that differs by case or text | `TitleChanged`, nothing closes |  |
| CL-4 | `WindowCloser` | CB-089 | Close Notepad manually, then `close(old_id, ..)` | `Gone` |  |
| CL-5 | `WindowCloser` | CB-091 | `close(id, "")` on a Notepad with a different title | `Posted` (no title check) |  |
| PK-1 | `ProcessKiller::kill_window_owner` | CB-087 | Notepad with unsaved text, ignore the prompt; `kill_window_owner(id)` | Notepad terminated without prompt |  |
| PK-2 | `ProcessKiller::kill_pid` | CB-095 | Start a throwaway `ping -t localhost`; `kill_pid(pid)` | Process gone, `Ok` |  |
| PK-3 | `ProcessKiller` | CB-096, T3 | `kill_pid` for `csrss.exe`, `explorer.exe`, own service PID, 0, 4 | All `Protected`, nothing killed |  |
| PK-4 | `ProcessKiller::kill_window_owner` | CB-096, T3 | Open Windows Calculator (UWP); `kill_window_owner` of its window | Calculator's own process killed; `ApplicationFrameHost.exe` and other UWP apps survive. If the frame-host child lookup finds nothing, result must be `Protected`, not a kill |  |
| PK-5 | `ProcessKiller` | - | `kill_pid` for another user's / elevated process from a non-admin context | `AccessDenied`, no panic |  |
| WP-1 | `Win32Processes` + `sample_with_watch` | CB-029 | `watch_process=ping.exe=Ping`; run `ping -t localhost` (no window of title "Ping") | One entry titled `Ping`, `ids=[]`, `pid` set |  |
| WP-2 | same | CB-030 | Stop ping | No entry |  |
| WP-3 | same | CB-031 | Watch `notepad.exe=Untitled - Notepad` with that Notepad open | One entry, has the window id AND the pid |  |
| WP-4 | same | CB-032 | Two Notepads, watch `notepad.exe` | Single pid (first in snapshot) |  |
| WP-5 | same | - | Watch `NOTEPAD.EXE` | Matches `notepad.exe` (case-insensitive) |  |
| HN-1 | `host_from_title` (pure part is unit-tested) | - | In Chrome, Edge and Firefox open a normal page, an untitled page (a bare `.txt`/image URL), and a page whose title contains a URL | Normal page: `None`. Untitled: host. Record the real suffix strings each browser uses (incl. Edge with profile, "and N more pages") and compare with `strip_browser_suffix` |  |
| HN-2 | `AddressBarSource` | - | Not implemented yet | n/a: decide whether UI Automation is worth adding after seeing HN-1 |  |

## 2. Key protection and enrollment (P3-7)

Windows build: ____________. Needs the real server. Run `wyt-service enroll` and `--console` as
described in `client-rs/crates/service/README.md`.

> **CI:** SV-1 to SV-9 are automated against the mock server (SV-4, SV-10 and SV-12 partially; SV-11 not). See "Automated checks (CI)".

| # | Area | Steps | Expected | Result (pass/fail, Windows version, notes) |
|---|---|---|---|---|
| SV-1 | Key file | `enroll` as Administrator (no `WYT_DATA_DIR`) | Creates `C:\ProgramData\WYT\device.key` | |
| SV-2 | Key ACL | `icacls C:\ProgramData\WYT`, and on `device.key` | Only `NT AUTHORITY\SYSTEM` and `BUILTIN\Administrators` with full control, no `Users`, inheritance disabled | |
| SV-3 | Standard user | Try to read `device.key` and `service.toml` as a standard user | Denied | |
| SV-4 | DPAPI blob | `Format-Hex device.key`; copy the file to another machine | 100+ bytes of DPAPI blob, not 32 raw bytes, no seed pattern; does not decrypt elsewhere (machine scope) | |
| SV-5 | Enroll twice | Run `enroll` again | Refuses ("already enrolled"); the token file is gone after the first success | |
| SV-6 | Valid token | Enroll with a fresh token | Server lists the device with the machine name; `service.toml` has `device_id`; no token on disk (`findstr /s /m <token> C:\ProgramData\WYT\*`) | |
| SV-7 | Bad tokens | Reuse the token; then an expired token | `403 token_invalid`; `403 token_expired` | |
| SV-8 | Signed requests | After enrollment run `--console` | Server sees `/v1/config` and `/v1/rx` with valid signatures (no `bad_signature`, `nonce_replayed`, `timestamp_out_of_window` in its log) | |
| SV-9 | Clock skew | Set the PC clock 10 minutes off | First request rejected with `timestamp_out_of_window`, the client corrects itself and carries on | |
| SV-10 | Revoked device | Revoke the device in the parent UI | Client logs the 401s, keeps retrying, closes windows once two failures and 60 s have passed (CB spec section 5) | |
| SV-11 | TLS | Private-CA certificate installed in Trusted Root; then an untrusted certificate | Trusted: connects. Untrusted: fails, log shows the TLS error | |
| SV-12 | Network down | Unplug the network or stop the server | Requests fail within about 20 s (timeout), the loop keeps running; nothing is closed during the first 60 s | |

## 3. Service lifecycle and enforcement (P3-6)

Windows build: ____________

> **CI:** SV-14 fully, SV-13 partially (`msi-checks.ps1`). The rest needs a session, a reboot or standby.

| # | Area | Steps | Expected | Result (pass/fail, Windows version, notes) |
|---|---|---|---|---|
| SV-13 | Service start | `sc create` / `sc start` | State Running as LocalSystem; `wyt-service.log` appears and rotates (tiny limit) without losing the service | |
| SV-14 | Service stop | `sc stop` | Stops within a couple of seconds, state Stopped, log says "stopped". The control manager sees StopPending at once; a loop stuck in a blocking call gets 2 s, then the process ends anyway (log: "ending anyway") | |
| SV-15 | Autostart | Reboot with `start= auto` | Starts without a logged-on user (log shows "no interactive account" or nothing to do) and picks up the user after logon | |
| SV-16 | User switching | Fast user switching / logoff | No crash; requests stop while nobody is on the console | |
| SV-17 | Verified account | Compare `account` in `/v1/rx` with `whoami /user` | SID and name match the logged-on user | |
| SV-18 | Sampling | Open Notepad and a browser (run `--console` as the user) | Server shows both titles; Notepad `process` is `notepad.exe`; rx interval equals `sample_interval_seconds` | |
| SV-19 | Config refresh | Change the interval and `warn_seconds` on the server | Client follows within 5 minutes | |
| SV-20 | Close and kill | Limit with 0 s left on Notepad; then with unsaved text | After `grace_period_seconds` the window gets `WM_CLOSE`; with an unsaved-changes prompt it is killed `kill_after_seconds` later | |
| SV-21 | Watched process | `watch_processes` windowless process | Reported with its synthetic title | |
| SV-22 | Standby | Sleep 10+ minutes with Wi-Fi slow to reconnect | No windows closed; log shows "resume from standby detected" | |
| SV-23 | Hibernate | Hibernate and resume | Same as SV-22 | |
| SV-24 | Standby, server down | As SV-22 with the server really stopped | Windows are still closed about 60 s after wake-up (grace restarts at resume, it does not disappear) | |

## 4. Session helper and IPC (P3-8)

Windows build: ____________

> **CI:** HI-1 (pipe DACL), HI-3 (squatting) and HI-23 (free instance) only; everything with a user session is manual.

None of this was run: the Windows code was only type-checked and linted for
`x86_64-pc-windows-gnu`. Use a VM with the service installed as in `crates/service/README.md`, the
helper next to it (or `helper_path` in `service.toml`), and a dev server with two children and a parent
account (rows HI-16 to HI-22 and HI-26 need two child accounts on one PC). `wyt-service` runs as LocalSystem, no `--console`. Every logged-on account is tracked at once (CB-300..CB-315).

| # | What | Steps | Expected | Result (pass/fail, Windows version, notes) |
|---|---|---|---|---|
| HI-1 | Pipe DACL | `Get-ChildItem \.\pipe\ \| ? Name -like wyt-helper*`; with Sysinternals `pipelist`/`accesschk \.\pipe\wyt-helper-v1` | Only `SYSTEM` (all) and `INTERACTIVE` (read/write, no "create pipe instance"). No `Everyone`, `NETWORK`, `ANONYMOUS`. |  |
| HI-2 | No remote client | From a second PC run `Get-Content \<pc>\pipe\wyt-helper-v1` (SMB open, firewall off) | Access denied / pipe not found; nothing in the service log. |  |
| HI-3 | Squatting | Stop the service, start a PowerShell `NamedPipeServerStream('wyt-helper-v1')` as an admin, start the service | Service logs the `CreateNamedPipeW` failure and stops with an error instead of serving a pipe someone else owns. |  |
| HI-4 | Helper per session | Log on as the child on the console | Within about 2 s the log shows `helper: Launched { session: N, .. }` and `helper connected: session N, account <child> (<SID>)`; `Get-Process wyt-helper` shows it with owner = the child (`-IncludeUserName`), no console window. |  |
| HI-5 | No helper for session 0 / logon screen | Reboot, stay at the logon screen | No `wyt-helper` process, no `Launched` event; `wyt-service` keeps running. |  |
| HI-6 | Verified account in `/v1/rx` | With the child logged on, read the rx body on the server (or `wyt-service.log` debug) | `account.sid` and `account.name` equal `whoami /user` of the child, not the SYSTEM account. |  |
| HI-7 | Spoof attempt | As the child, run a copy of `wyt-helper` patched (or a script using `NamedPipeClientStream`) that sends `Hello` with the parent's SID/name and session id 0 or the parent's session | Service logs `claimed session ... but the OS says ...: using the OS values`; `/v1/rx` still carries the child's SID; nothing is shown in the parent's session. A script that skips `Hello` and sends other data is dropped after the log line `before Hello`. |  |
| HI-8 | Helper killed by the child | `Stop-Process wyt-helper` as the child (Task Manager), repeat 6 times quickly | Respawned each time (first at once, then after 2, 4, 8 ... s, capped at 60 s); after 30 s of stability the delay resets. The service never crashes. While no helper is connected nothing is sampled (log: `no interactive account`). |  |
| HI-9 | Dialogs reach the child's session | Give the child a limit with 0 s left and an open Notepad | The helper writes `TIME UP: ...` (placeholder: look in the helper's stderr/attached debugger; real dialogs are P3-9); after the grace period Notepad gets `WM_CLOSE` from the helper (`CloseWindow`), not from the service. |  |
| HI-10 | Fast user switching | Child logged on with a game open, switch user to the parent (Win+L, "Switch user"), log on as parent | Child session shows `Disconnected`: its helper stays alive (no respawn storm). Parent session gets its own helper. **Both accounts are tracked** (`account ... is now tracked` for each; one `/v1/rx` per account per interval, each with its own SID). The child keeps being tracked while the game runs; the child's dialog never appears on the parent's desktop. After switching back both are still tracked. |  |
| HI-11 | RDP | RDP in as the child while another user is on the console, then close the RDP window without logging off | Helper starts in the RDP session and the child is tracked **together with** the console user (two accounts, two rx per interval). After the disconnect the helper keeps running (state Disconnected); the child is still tracked while a program of the RDP session runs and no longer sends `/v1/rx` once the session has no windows (CB-312). |  |
| HI-12 | Logoff | Child logs off | `SessionGone` / the helper exits; log shows `account <SID> is no longer logged on, tracking stopped`; no more `/v1/rx` for that SID, other logged-on accounts are unaffected; no new helper is started for the session while it has no user; the id reused by the next logon gets one at once. |  |
| HI-13 | Service restart | `sc stop` / `sc start` with the child logged on | The old helper sees the pipe close and exits; the new service starts one fresh helper (`Get-Process wyt-helper` count is 1 afterwards, never 2). If the service is down when a helper starts, it retries every 2 s. |  |
| HI-14 | Helper path | Set `helper_path` to a non-absolute path / a missing file | `LaunchFailed` logged with a backoff; service keeps running. Make sure `helper_path` points into a folder the child cannot write to (`icacls`). |  |
| HI-15 | `win_token` | Run the helper as the child and as an admin | `Hello` log line shows the right pid, session id and SID of that user. |  |
| HI-16 | Two simultaneous sessions, own windows | Two children (A, B) mapped to two children in the web interface; A on the console and B over RDP, both logged on and both with a browser open on a different site | Log shows both accounts tracked; the dashboard records A's site for A's child and B's site for B's child and neither site for the other (each `/v1/rx` body lists only the windows of its own session). Check with `wyt-service.log` (debug) or the server's activity list. |  |
| HI-17 | Limits and dialogs never cross | Same setup as HI-16; give child A a limit with 0 s left for the game both have open, leave B's limit with time | After the grace period A's game is closed by A's helper and A's desktop shows "Time is up"; B's game stays open and B's desktop shows nothing. Repeat with the roles swapped. |  |
| HI-18 | Switch user, nobody at the display | A logged on and playing, switch to B (A becomes `Disconnected`); let A's limit run out | A is still tracked (the game runs in the disconnected session): the time-up and the close happen in A's session although B is at the screen; B sees no dialog of A. After closing every program in A's session, `/v1/rx` for A stops (CB-312); a new window in A's session (switch back) resumes it. |  |
| HI-19 | RDP and console, same user | Log on as A on the console, then RDP in as A (Windows may disconnect the console session; with the "limit sessions" policy off both stay) | One account A, tracked once, with the windows of both sessions; no second rx stream for the same SID; a dialog is shown in the session whose helper receives it (the active one wins a tie, see the note in `hub.rs`). |  |
| HI-20 | Unassigned account | Add a new local Windows user, log on once (the first time the PC reports it) | Within one interval the dashboard card "Unassigned accounts" lists the new account with its name; nothing is recorded for it; the account may use the default allowance (`unassigned_daily_minutes`, default 30 min per local day) and is closed when it is used up (set the global value to 1 for the test); the time-up dialog is shown in that account's session only. Log off and on again the same day: the used time is still counted (CB-300). |  |
| HI-21 | Parent decides | With the account of HI-20 logged on, click "This is <child>" on the card | Within five minutes at most (config refresh, or at once when the next `/v1/rx` answer shows the new status) the account is judged by the child's limits and its activity is recorded for the child; the card entry is gone. "Parent / untracked" instead: the account is never closed; its activity is not recorded; the log shows exactly one `/v1/rx` for it after the service started. |  |
| HI-22 | Windows of every session are seen | With A and B logged on (HI-16), look at the service log with debug logging, or at the first rx body of each | Each account's rx body lists real windows of that account's session. The windows are listed by each session's helper (`ListWindows`, protocol v2), not by the SYSTEM service, which in session 0 would see none of them (`EnumWindows` only sees the desktop of the calling window station). If the rx body is empty although windows are open, look for a `wyt-helper.exe` in that session and a "could not list its windows" line in the service log (HI-24, HI-25). |  |
| HI-23 | The pipe always has a free instance | Connect two clients at once; then connect and close a client five times in a row; then connect once more (a script with `NamedPipeClientStream`, or two helpers) | Every connection succeeds within a few seconds, never "all pipe instances are busy" (error 231) and never a connect timeout; the service log shows no accept errors. A thread of the service accepts on its own, so this holds while the main loop is blocked in an HTTP request (unit tests: `pipe::tests`, fake instances) |  |
| HI-24 | Helper-based enumeration: the no-helper case | With A logged on and playing a limited game, kill `wyt-helper.exe` of A's session in Task Manager (the service starts a new one at its next planning round, within about 15 s) | In the service log exactly one warning "no helper for ... its windows cannot be seen, nothing to enforce" (or "could not list its windows") while the helper is gone, **no** `/v1/rx` for A in that time, and **no** window closed by the service itself. When the new helper is up, rx and enforcement resume and the log needs no further line |  |
| HI-25 | A helper dies in the middle of a request | Suspend `wyt-helper.exe` of A (Process Explorer or `pssuspend`) for 10 s, then resume; then kill it while it is suspended | While suspended: one warning "did not answer within 3000 ms" per outage, the service loop keeps running (other accounts unaffected, CB-310), a late answer after resuming is ignored. Killed: "died mid-request" and the helper is dropped, then as HI-24 |  |
| HI-26 | Windows come from the helper in a second session | With A on the console and B in RDP (HI-16), each with a different limited game open | A's `/v1/rx` lists A's game only, B's lists B's only (the service cannot see either desktop itself); closing B's game at time-up posts `WM_CLOSE` to B's window through **B's** helper |  |

## 5. Helper windows and sounds (P3-9)

Windows build: ____________

> **CI:** nothing in this section is automated (dialogs and sounds need a desktop).

None of this was run: `crates/helper/src/win.rs` was only type-checked and linted for
`x86_64-pc-windows-gnu`. The text, ordering and show/destroy rules are unit-tested in
`crates/helper/src/{format,dialog}.rs`. Drive the helper by hand with a fake service (or through
the real service as in HI-9). Debug mode (`disable_enforcement`, CB-014) is a local switch: an empty
file `%ProgramData%\WYT\disable-enforcement`, read when the service starts. The service then tells
every helper over IPC (`ShowErrors`), so the error window with the would-be-action text
(CB-092/093) can appear.

| # | What | CB ids | Steps | Expected | Result (pass/fail, Windows version, notes) |
|---|---|---|---|---|---|
| UI-1 | Time-low window | CB-138, CB-051 | Send `ShowWarning` with one row | Window `Wasted Youth Tracker <ver> - Time is almost up` at about X42 Y42, caption `Your time is almost up for:`, one bullet per window title, always on top, does **not** steal the focus from the app being typed into; one 523 Hz beep of 0.5 s |  |
| UI-2 | Time-low destroy | CB-055 | Then send `ShowWarning` with no rows | Window disappears; no sound |  |
| UI-3 | Time-up window | CB-139, CB-047, CB-057 | Send `ShowTimeUp` with two rows | Window `... - Time is up`, `Your time is up for:`, each title once as a bullet, an **Ask for more time** button, horizontally centred near the top, always on top, no focus steal; three 1000 Hz beeps |  |
| UI-4 | Time-up replace and destroy | CB-056, CB-057 | Send `ShowTimeUp` again with a different row, then with no rows and no message | The window is replaced (one window only), beeps again; the empty message closes it |  |
| UI-5 | Offline notice | CB-109 | `ShowTimeUp` with no rows and a message | Window with the message and no table; three beeps |  |
| UI-6 | Status window | CB-140, CB-144, CB-135..137 | `ShowStatus` with 3 limits (one locked, one without a title, two sharing a name) and then with 25 rows | Columns Lock/Limit/Title/Now Left/Current Slot/Next Slot/Total Left, `L` on the locked row, `H:MM:SS` times, titled rows first by name, untitled last; shared names both present; 20 rows visible, scrollbar for the rest; normal window (not on top), takes focus, silent |  |
| UI-7 | OK / Enter / Escape | CB-146 | For each window: click OK, press Enter, press Esc, click the title-bar X | The window closes each time; the helper keeps running and the next `Show*` works |  |
| UI-8 | Error window gate | CB-014, CB-147, CB-143, CB-092 | Service without the `disable-enforcement` file: give a limit 0 s and let the grace period run out. Then stop the service, create the empty file `%ProgramData%\WYT\disable-enforcement`, start it, repeat | First run: window closed, no error window. Second run: nothing is closed or killed; an always-on-top `... - Error` window `enforcement disabled: close/kill '<title>' (<id>)` with a 2000 Hz beep of 1 s. Kill the helper: the respawned one shows the window again (it gets `ShowErrors` on connect) |  |
| UI-9 | Long/odd text | CB-037 | Title with 200 characters, with `&`, with non-Latin letters (e.g. `Ж`, `日本`) | Table readable (window width capped, text scrolls); `&` shown literally in the table; Unicode intact in the edit control. Note the fixed-font cell size estimate (8x16) against the real font at 125 %/150 % DPI: text must not be clipped |  |
| UI-10 | Sounds muted | CB-141..143 | Mute the system sound scheme / set volume to 0, then unmute | Beep tones follow the speaker volume, not the Windows sound scheme; if a machine has no beep device nothing crashes (the helper just stays silent) |  |
| UI-11 | Sound blocks UI? | CB-142 | Send `ShowTimeUp` then `ShowStatus` immediately | Status appears at once, while the beeps are still playing (they run on their own thread) |  |
| UI-12 | Child cannot kill the UI by closing | CB-146 | Close every window, then send another `ShowWarning` | New window appears (the helper recreates it) |  |

## 6. Offline queue and cached enforcement (P3-10)

Windows build: ____________

> **CI:** OF-1, OF-2 and OF-7 (and OF-3 partially) in `service-checks.ps1`; OF-4 to OF-6, OF-8 and OF-9 are manual.

The queue and cache logic is unit tested on Linux against in-memory stores
(`crates/service/src/queue.rs`, `crates/service/tests/offline.rs`, `crates/core/src/limit_cache.rs`) and the flush
runs end to end against the production server image (`e2e/run.sh`, "offline" step). What no Linux run can show is
below. Use the installed service against a dev server; stop and start the server's web container to simulate
an outage. `queue.bin` and `limits.bin` live in `C:\ProgramData\WYT`.

| # | What | CB ids | Steps | Expected | Result (pass/fail, Windows version, notes) |
|---|---|---|---|---|---|
| OF-1 | DPAPI protection of the files | CB-210 | With the server stopped, let the child open a window titled `SecretTitle123` for a few samples. Look at `queue.bin` and `limits.bin` as Administrator (`Format-Hex`, or `Select-String SecretTitle123`) | No readable title in either file (DPAPI blob); sizes grow with samples |  |
| OF-2 | ACL | CB-210 | `icacls C:\ProgramData\WYT\queue.bin`; try to open it as a standard user | Only SYSTEM and Administrators; the standard user is denied |  |
| OF-3 | Flush after a real outage | CB-212 | Stop the server for 5 minutes with the child active, start it again | Within about one sample interval the dashboard shows the activity of the outage (right times, once); `queue.bin` drops to an empty state; the log shows "sent N queued sample(s)" |  |
| OF-4 | Reboot while offline | CB-213, CB-202 | With the server down, reboot the PC, log on, open a game that was near its limit | The service starts, loads both files (DPAPI machine scope survives the reboot), keeps enforcing from the cache without waiting for the server, and the queue keeps growing |  |
| OF-5 | Enforcement from the cache | CB-202, CB-205 | Child has 2 minutes left on a limit; stop the server; keep the game open | The time-low and time-up dialogs appear on the child's desktop from the cached numbers; the window is closed when the cached time runs out, **not** at the offline grace period; a window with time left stays open for longer than `offline_grace_period_seconds` |  |
| OF-6 | Unknown window offline | CB-204 | Server stopped; open a program never used before | It is left alone for `offline_grace_period_seconds`, then the "server is unreachable" notice and close |  |
| OF-7 | Corrupt files | CB-215 | Stop the service, overwrite `queue.bin` and `limits.bin` with random bytes, start it | The log says the queue/cache are corrupt and empty ones are used; the service keeps running and enforcing |  |
| OF-8 | Upgrade keeps the backlog | CB-213 | Queue some samples (server down), upgrade the MSI in place, start the server | The queued samples still arrive after the upgrade (the files are not owned by an MSI component) |  |
| OF-9 | Standby | CB-202 | Child's game open, server down, put the PC to sleep for 30 minutes, wake it | Cached remaining time shrinks by at most 120 s for the whole gap (not by 30 minutes) |  |

## 7. MSI installer (P3-12)

Windows build: ____________. Take a VM snapshot first and restore between destructive rows.

> **CI:** MI-1 to MI-6, MI-8 to MI-12, MI-14 to MI-18, MI-20 (when signed), MI-22 to MI-25 and MI-34 run in `msi-checks.ps1` (MI-3 partially). MI-7, MI-13, MI-19, MI-21 and the wizard rows MI-26 to MI-33, MI-35 to MI-40 and MI-41 to MI-43 are manual.

Nothing about the MSI could be built or run in Docker/Linux: the WiX source, `candle`/`light`, the
custom action DLL inside `msiexec`, the service registration, ACLs, signing and the upgrade path
are all unverified. Use a clean Windows 10/11 VM with a snapshot, a dev server with a parent
account (the uninstall code endpoints of P3-12.6 are on the server) for rows MI-14 and up.
Record pass/fail and the Windows version per row.

Build first: `cd client-rs; ./crates/installer/scripts/build-msi.ps1` (or take the artifact of
`.github/workflows/client-msi.yml`; note whether CI itself succeeded, including the `candle` and `light` steps, whose full output the build log shows).

| # | Area | Steps | Expected | Result (pass/fail, Windows version, notes) |
|---|---|---|---|---|
| MI-1 | Build (CI) | Run the workflow on `windows-latest` | Green; artifact `wasted-youth-tracker-msi-...`; on a candle/light error read its message in the log and fix `main.wxs` or `build-msi.ps1` (`-SkipIce` tells a compile error from an ICE validation error) |  |
| MI-2 | Install, no token | `msiexec /i x.msi /l*v i.log` on a clean PC | Installs; files in `C:\Program Files\Wasted Youth Tracker\`; service `WytService` exists, LocalSystem, start type Automatic, **not running** (no enrollment) and the install did not fail with error 1920 |  |
| MI-3 | Install + enroll | `msiexec /i x.msi /l*v i.log SERVER=http://<dev> ENROLL_TOKEN=<token>` | Install succeeds; `C:\ProgramData\WYT\service.toml` has `device_id`; `device.key` is a DPAPI blob; the service is Running; the server lists the device and `/v1/config` calls arrive signed |  |
| MI-4 | Enroll failure | Same with a used token, then with a wrong `SERVER`, then without `SERVER` | Install fails (1603) with the plain-language reason of `docs/installing-client.md`, rolled back: no service, no files in Program Files; no `device.key` written for a rejected token |  |
| MI-5 | ACLs | `icacls C:\ProgramData\WYT` and on `device.key`; try to read as a standard user | Only SYSTEM and Administrators, inheritance off; standard user denied; the same after the service restarted |  |
| MI-6 | Token never logged | After MI-3 run `findstr /s /i "<token>" i.log C:\ProgramData\WYT\* C:\Windows\Temp\*.log %TEMP%\*.log`; also open `i.log` and read the `WytEnroll` lines | Token appears nowhere (the enrollment is an immediate action without `CustomActionData`); `ENROLL_TOKEN` and `UNINSTALL_CODE` show `(*******)` |  |
| MI-7 | Autostart | Reboot without logging in; then `sc query WytService` | Running without a user session; service log shows the start; helper appears after logon |  |
| MI-8 | Failure recovery | Kill `wyt-service.exe` in Task Manager | Service restarts after ~30 s |  |
| MI-9 | Service start condition | Install with a token, uninstall (with code), install again without a token on a PC that still has `service.toml` | Second install starts the service (the `WYT_ENROLLED` search worked) |  |
| MI-10 | Upgrade keeps identity | Install v0.1.0 with a token; note `device_id` and a hash of `device.key`; build the same MSI with `version` bumped to 0.1.1; `msiexec /i new.msi /qn` | Upgrades in place; same device id and key hash; the server shows one device (not two); service Running; old files replaced |  |
| MI-11 | Upgrade with token by mistake | Upgrade with `ENROLL_TOKEN=<fresh>` | Succeeds, token **not** consumed (check in the UI), key unchanged |  |
| MI-12 | Downgrade | Install 0.1.1, then the 0.1.0 MSI | Refused with the downgrade message |  |
| MI-13 | Upgrade during use | Upgrade while a helper dialog is open | Helper and service replaced without a reboot request; if a reboot is requested, record it |  |
| MI-14 | Uninstall without code | `msiexec /x x.msi /qn` and also Apps & features | Fails or asks for the code (full UI: the code page, see MI-37); the "Only a parent can remove ..." text is shown/logged for `/qn`; the service is still installed and Running; nothing removed |  |
| MI-15 | Uninstall with a valid code | Parent UI issues a code; `msiexec /x x.msi UNINSTALL_CODE=<code>` | Succeeds; service, files and `device.key`/`service.toml` gone; the server shows the device revoked/uninstalled; the code cannot be reused |  |
| MI-16 | Uninstall with a wrong/expired code | Wrong code, then expire one | Fails, rolled back, device still working |  |
| MI-17 | Uninstall offline | Disconnect the network, valid code | Fails with "needs the server" (no bypass); works after reconnecting with a **new** code if the old one expired |  |
| MI-18 | Uninstall of an unenrolled PC | Install with no token, uninstall without a code | Succeeds |  |
| MI-19 | Standard user | Run the MSI from a standard account | UAC asks for admin credentials (per-machine install); cancelled = nothing installed |  |
| MI-20 | Signing | Right-click the MSI, `exe`s and DLL: Digital Signatures; `signtool verify /pa` | Valid, timestamped; unsigned build is labelled UNSIGNED and SmartScreen warns as expected |  |
| MI-21 | Windows Defender / SmartScreen | Install the signed MSI on a fresh VM with Defender on | Note any detection of the service or DLL (a custom action DLL that calls the network is a classic false positive) |  |
| MI-22 | Repair | `msiexec /fa x.msi` | Files restored; enrollment, key and device id unchanged |  |
| MI-23 | Install path with a space and 32-bit shell | Run from a 32-bit cmd | Installs in `Program Files` (64-bit), not `Program Files (x86)` |  |
| MI-24 | Missing data dir | Delete `C:\ProgramData\WYT` then repair | Recreated with the right ACL |  |
| MI-25 | Build with the UI | `build-msi.ps1` (candle/light with WixUIExtension) | No unresolved reference (`WelcomeDlg`, `VerifyReadyDlg`, `MaintenanceWelcomeDlg`, `MaintenanceTypeDlg`, `CancelDlg`, `ExitDialog`, `WixUI_Bmp_Banner`, `WixCA`); `check-wix.py` also passes. If a stock id differs, adjust `main.wxs` and `check-wix.py` |  |
| MI-26 | Wizard install | Double-click the MSI as admin on a clean PC; Welcome, Next | The server/token page ("Connect this PC to your server") follows; layout readable at 100% and 150% scaling, no clipped text, Tab order and Enter/Esc work |  |
| MI-27 | Input errors, empty | Press Next with both boxes empty, then with only the server | A pop-up with the matching text ("Please enter the server address ...", "... the enrollment token ..."); OK returns to the page, values kept |  |
| MI-28 | Input errors, shape | Server `wyt.example.org` (no scheme); URL in the token box; token with a space; half a token | Each shows its own text from the table in `docs/installing-client.md`; the token never appears in any message |  |
| MI-29 | Input error, unreachable | Valid shape, server `https://does-not-exist.invalid`, then PC offline | "This PC cannot reach the server" within ~10 s; Next works again after fixing; the installer UI does not freeze visibly (note how long it blocks) |  |
| MI-30 | Input error, wrong site | Server `https://example.org` | "does not look like a Wasted Youth Tracker server" |  |
| MI-31 | Server hint page | Parent "Add device" page | Server address in its own box and the `msiexec ... /qn` line; pasting both into the wizard enrolls |  |
| MI-32 | Wizard install, token refused | Used token; expired token (issue, wait or edit the DB in the dev server); PC clock +1 h | Each ends with its plain-language message in an error dialog **before** "ended prematurely"; nothing left installed; log has the "Technical detail" line and no token |  |
| MI-33 | Last page | Successful wizard install | Page tells what to do next and shows the server address; "Open the dashboard" is ticked and opens the address in the default browser (as the user, not elevated); unticked does nothing |  |
| MI-34 | Silent install with properties | `msiexec /i x.msi /qn SERVER=... ENROLL_TOKEN=...` and with a bad token | No dialogs; success, or exit 1603 with the friendly text in the log |  |
| MI-35 | Command-line values with the full UI | `msiexec /i x.msi SERVER=... ENROLL_TOKEN=...` | The server/token page is skipped; Ready, install, last page with the dashboard link |  |
| MI-36 | Upgrade by double-click | Double-click the newer MSI on an enrolled PC | No server/token page (`WYT_ENROLLED`); upgrades; last page says nothing else to do |  |
| MI-37 | Remove from Apps and features | Settings, Apps, Wasted Youth Tracker, Uninstall; with and without a code | After Windows' confirmation the "Only a parent can remove this program" page opens with the explanation (no Back button); empty code: pop-up; valid code: removed, last page says so |  |
| MI-38 | Remove from the maintenance page | Double-click the MSI, Remove | Code page with Back; Back returns to the type page; Next with code leads to Ready, then removal |  |
| MI-39 | Code errors | Empty, `AB`, wrong code, expired code, used code, 5 wrong then the right one | Shape errors pop up before removal; wrong/used/burned/expired show their messages after the attempt; nothing removed and the service keeps running every time; the code never appears in the log |  |
| MI-40 | Uninstall offline, and not admin | Valid code, network off; then a standard user's `msiexec /x /qn` | Offline: "cannot reach the server ... hotspot" and still installed; standard user: the administrator message (or Windows' credential prompt), not only error 1925 |  |
| MI-41 | Rollback after enrollment | Install with a valid token while a later step fails (for example make `C:Program FilesWasted Youth Trackerwyt-helper.exe` unwritable, or kill the install during file copy); then install again with a **new** token | Install fails and rolls back; `C:ProgramDataWYTdevice.key` and `service.toml` are gone again (`WytUndoEnroll` line in the verbose log); the retry enrolls cleanly; the log shows no secret |  |
| MI-42 | Elevation of the immediate actions | Install with a token (a) by double-click of the **.msi** as an administrator, accepting UAC (**expected to be refused**: first real run, see MI-44 for the launcher that fixes it), (b) `msiexec /qn` from an elevated prompt, (c) as a standard user typing administrator credentials in the UAC prompt, (d) `msiexec /qn` from a non-elevated prompt; repeat (a) to (d) for a removal with a code | (a) to (c) enroll/remove; (d) is stopped by the launch condition ("must be installed by a Windows administrator") before anything changes; with a policy-elevated standard user the action itself refuses with the same text; the log shows `Privileged`-related lines and no secret |  |
| MI-43 | No secret in the log, all channels | After MI-3, MI-15 and a wrong-code run, search all logs for the token and the code | No `CustomActionSchedule`/`CustomActionData` line contains a secret (none carries data for these actions); `ENROLL_TOKEN` and `UNINSTALL_CODE` show `(*******)` where they appear |  |
| MI-44 | Setup launcher elevates | Double-click `wasted-youth-tracker-X.Y.Z-setup.exe` (a) as an administrator, (b) as a standard user typing administrator credentials; also `wasted-youth-tracker-X.Y.Z-setup.exe /qn SERVER=... ENROLL_TOKEN=...` from a non-elevated PowerShell, then `$LASTEXITCODE` | (a) and (b): the UAC prompt appears, then the wizard, and the enrollment works (the plain `.msi` double-click is known to be refused); the silent run prompts for UAC and returns 0; a refused option (`TRANSFORMS=x`) returns 1 without any prompt from the installer; no leftover `wyt-setup-*` folder in `%ProgramData%` afterwards |  |
| AL-01 | Blocked site | Add `youtube.com` to the child's block list, open it in Chrome as the child | A message appears, the window closes after about 5 s; other sites are untouched |  |
| AL-02 | Blocked program | Add `notepad.exe` to the block list, start Notepad | Same message, Notepad closes after about 5 s |  |
| AL-03 | Allowed program with no time left | Allow `calc.exe`, use up the total limit, open Calculator | It stays open; other windows are closed as usual |  |
| AL-04 | Sign out at the end of the time | Set "when the time is up" to sign out, run the total limit out with a window open | Warning, windows close, the account is signed out |  |
| AL-05 | Shut down on return | Set "on return" to shut down, use the time up, sign out and in again | A 30 s warning, then the PC shuts down (a sign-out if another account is signed in) |  |
| AL-06 | Path rule | Block `youtube.com/shorts`, open `youtube.com/shorts/x` and then `youtube.com/watch?v=x` in Chrome, Edge and Firefox | Only the Shorts page is blocked (the helper reads the address bar with UI Automation; Chrome and Edge show it without `https://`, which is fine) |  |
| AL-07 | Address bar not readable | Block `youtube.com/shorts`, open YouTube in a browser that hides or does not expose its address bar | Nothing is blocked by the path rule; a host rule still works through the window title |  |
| AL-08 | Temporary exception | Block `youtube.com`, add "Allow for a while: 15 minutes" for it, wait for the next config refresh (at most 5 minutes) | The site opens; after 15 minutes it is blocked again by itself |  |
| AL-09 | Ask for more time | Set "when the time is up" to sign out, run the time out, press **Ask for more time** in the message | "Your parent was asked" appears; the parent gets an alert (console, email, ntfy), taps *Give 15 min*, and the child can keep going before the sign-out (the next sample brings the time) |  |
| AL-10 | Asking twice | Press the button again within 10 minutes | "You asked a moment ago" and only one alert for the parent |  |
| MI-45 | Setup launcher unpack folder | While the launcher runs the wizard, as a standard user try to overwrite or delete `%ProgramData%\wyt-setup-*\wasted-youth-tracker.msi` | Access denied (the folder is created by the administrator; users can create files in `%ProgramData%` but not change an administrator's) |  |

Open points to decide after the first run: whether the `WytSecureDataDir` action leaves exactly
SYSTEM and Administrators on the folder (MI-5, MI-24; `util:PermissionEx` did not, first CI run), whether the `WYT_ENROLLED` `DirectorySearch` with `[%ProgramData]`
works at AppSearch time (MI-9; fallback: registry marker written by the enroll action), and whether
the uninstall-code page opened from Apps and features really appears (MI-37; the UI sequence `Show` for `WytUninstallDlg` depends on how Windows starts the removal, fallback: only the maintenance page and the command line), and how long the `/health` check blocks the wizard (MI-29).

## 8. Deviations from the AHK behaviour (decided during sign-off)

| CB id | AHK did | Rust client does | Why accepted |
|---|---|---|---|
| CB-300..315 | One user only (the account the script runs as) | Every logged-on Windows account is tracked at once, each with its own state and `/v1/rx`; unassigned accounts under the server default allowance; untracked ones reported once | Decided by the parent: track all accounts, and ask the parent to assign each new account or leave it untracked (`docs/client-behavior.md` 8.9) |
| CB-160..165 | `ShutdownTime` snippet (not wired into the AHK client, only a TODO for #52) | Nothing: dropped. **Decided by the parent (dropped)** | The value is written only on a *clean* shutdown, so it cannot reveal a crash; the stated goal (alert when the client stopped reporting) is already served by the server's per-device last-seen time. If it is wanted later: a "last clean shutdown" field in `/v1/rx` plus a registry adapter (`HKLM\SYSTEM\CurrentControlSet\Control\Windows\ShutdownTime`, FILETIME to epoch, `None` when missing: CB-160..163, CB-165) |

## 9. Where each CB case is covered

Every `CB-nnn` is exercised by a unit test (see `client-rs/crates/core/COVERAGE.md` and the test
names `cbNNN_...` in the other crates), by `e2e/run.sh` against the real server image, or by a row
above. Cases the pure core defers belong to other crates:

| CB cases | Covered by |
|---|---|
| CB-001..010, 014, 019..022, 025..027, 029..031, 033, 034, 037 (filtering, config parsing) | core unit tests; CB-021..032 also section 1 |
| CB-040..054, 065, 069, 080..097, 100..109 (limits, warnings, doom, offline) | core unit tests, `e2e/run.sh`; CB-086..096 also section 1 |
| CB-011..013, 015..017, 110..123 (config fetch, loop, logging) | service tests, sections 2-3 |
| CB-035, 036, 038, 041, 059..064, 067, 068 (protocol, errors) | protocol tests, `e2e/run.sh`, section 2 |
| CB-055..058, 070, 130..152 (dialogs, sounds, status table) | helper unit tests, section 5 |
| CB-300..315 (several accounts at once, default allowance) | core and service unit tests (`multi_account.rs`, `cb3NN_...`), `e2e/run.sh` multi-account step, rows HI-10..HI-22, HI-24..HI-26 (window lists come from the helpers) |
| CB-160..165 (`ShutdownTime`) | needs registry access; dropped, see the deviation in section 8 (decided by the parent); no manual row |
| CB-210..216 (offline queue and cache) | service tests, `e2e/run.sh` offline step, section 6 |

## 10. Sign-off

| Section | Date | Tester | Windows build | Rows failed (ids) | Fixed and re-run |
|---|---|---|---|---|---|
| 1 Adapters | | | | | |
| 2 Enrollment | | | | | |
| 3 Service | | | | | |
| 4 Helper and IPC (HI-1..HI-26) | | | | | |
| 5 Helper UI | | | | | |
| 6 Offline | | | | | |
| 7 Installer | | | | | |

Parity accepted by: ______________  Date: ____________  Commit / MSI build: ____________
