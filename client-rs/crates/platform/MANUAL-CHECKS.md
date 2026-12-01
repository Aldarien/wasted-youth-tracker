# Manual checks on a real Windows PC

Nothing here could be run in Docker (Linux can only type-check/lint the Windows code). Run these
with a small test binary or the service once P3-6 exists. Mark each row pass/fail with the
Windows version.

| # | Adapter | CB ids | Steps | Expected |
|---|---|---|---|---|
| WE-1 | `Win32Windows::windows` | CB-020, CB-024 | Open Notepad and Calculator; enumerate | Both titles with `notepad.exe` / calculator process image (Calculator on Win11 must show the real app process, not only `ApplicationFrameHost.exe`; note what you see) |
| WE-2 | `Win32Windows::windows` | CB-024, CB-027 | In Notepad open File > Open (owned dialog) | Dialog collapses into the Notepad window id/title; process is the dialog's process |
| WE-3 | `Win32Windows::windows` | CB-023 | Minimise a window; move one to another virtual desktop | Both are still listed |
| WE-4 | `Win32Windows` + `HiddenPolicy::RealHidden` | CB-023, T2 | Compare VisibleOnly vs RealHidden lists | VisibleOnly has no IME/helper windows; list RealHidden extras and decide if any is a real app |
| WE-5 | `Win32Windows::windows` | CB-021 | Enumerate with Explorer open | Windows with empty titles are returned (core drops them); `explorer.exe` listed here, filtered by core |
| FG-1 | `Win32Input::foreground` | - | Focus Notepad; call; lock the screen (Win+L) and call from a service/SYSTEM context | Notepad id/title/pid/process; `None` or no panic when locked |
| FG-2 | `Win32Input::idle_for` | - | Do not touch the PC for 20 s; call | About 20 s (+/- 1 s); resets to ~0 after moving the mouse; check from a SYSTEM service too (session 0 may read 0 or stale: record result) |
| CL-1 | `Win32Control` as `WindowCloser` | CB-086 | Notepad with no text; `close(id, title)` | `Posted`; Notepad closes |
| CL-2 | `WindowCloser` | CB-086/087 | Notepad with unsaved text; `close` | `Posted`; "Save?" prompt appears, window stays |
| CL-3 | `WindowCloser` | CB-088, CB-090 | Call with a title that differs by case or text | `TitleChanged`, nothing closes |
| CL-4 | `WindowCloser` | CB-089 | Close Notepad manually, then `close(old_id, ..)` | `Gone` |
| CL-5 | `WindowCloser` | CB-091 | `close(id, "")` on a Notepad with a different title | `Posted` (no title check) |
| PK-1 | `ProcessKiller::kill_window_owner` | CB-087 | Notepad with unsaved text, ignore the prompt; `kill_window_owner(id)` | Notepad terminated without prompt |
| PK-2 | `ProcessKiller::kill_pid` | CB-095 | Start a throwaway `ping -t localhost`; `kill_pid(pid)` | Process gone, `Ok` |
| PK-3 | `ProcessKiller` | CB-096, T3 | `kill_pid` for `csrss.exe`, `explorer.exe`, own service PID, 0, 4 | All `Protected`, nothing killed |
| PK-4 | `ProcessKiller::kill_window_owner` | CB-096, T3 | Open Windows Calculator (UWP); `kill_window_owner` of its window | Calculator's own process killed; `ApplicationFrameHost.exe` and other UWP apps survive. If the frame-host child lookup finds nothing, result must be `Protected`, not a kill |
| PK-5 | `ProcessKiller` | - | `kill_pid` for another user's / elevated process from a non-admin context | `AccessDenied`, no panic |
| WP-1 | `Win32Processes` + `sample_with_watch` | CB-029 | `watch_process=ping.exe=Ping`; run `ping -t localhost` (no window of title "Ping") | One entry titled `Ping`, `ids=[]`, `pid` set |
| WP-2 | same | CB-030 | Stop ping | No entry |
| WP-3 | same | CB-031 | Watch `notepad.exe=Untitled - Notepad` with that Notepad open | One entry, has the window id AND the pid |
| WP-4 | same | CB-032 | Two Notepads, watch `notepad.exe` | Single pid (first in snapshot) |
| WP-5 | same | - | Watch `NOTEPAD.EXE` | Matches `notepad.exe` (case-insensitive) |
| HN-1 | `host_from_title` (pure part is unit-tested) | - | In Chrome, Edge and Firefox open a normal page, an untitled page (a bare `.txt`/image URL), and a page whose title contains a URL | Normal page: `None`. Untitled: host. Record the real suffix strings each browser uses (incl. Edge with profile, "and N more pages") and compare with `strip_browser_suffix` |
| HN-2 | `AddressBarSource` | - | Not implemented yet | n/a: decide whether UI Automation is worth adding after seeing HN-1 |

## Session helper and IPC (P3-8), real Windows PC

None of this was run: the Windows code was only type-checked and linted for
`x86_64-pc-windows-gnu`. Use a VM with the service installed as in `crates/service/README.md`, the
helper next to it (or `helper_path` in `service.toml`), and a dev server with two mapped accounts
(a child and a parent/admin). `wyt-service` runs as LocalSystem, no `--console`.

| # | What | Steps | Expected |
|---|---|---|---|
| HI-1 | Pipe DACL | `Get-ChildItem \.\pipe\ \| ? Name -like wyt-helper*`; with Sysinternals `pipelist`/`accesschk \.\pipe\wyt-helper-v1` | Only `SYSTEM` (all) and `INTERACTIVE` (read/write, no "create pipe instance"). No `Everyone`, `NETWORK`, `ANONYMOUS`. |
| HI-2 | No remote client | From a second PC run `Get-Content \<pc>\pipe\wyt-helper-v1` (SMB open, firewall off) | Access denied / pipe not found; nothing in the service log. |
| HI-3 | Squatting | Stop the service, start a PowerShell `NamedPipeServerStream('wyt-helper-v1')` as an admin, start the service | Service logs the `CreateNamedPipeW` failure and stops with an error instead of serving a pipe someone else owns. |
| HI-4 | Helper per session | Log on as the child on the console | Within about 2 s the log shows `helper: Launched { session: N, .. }` and `helper connected: session N, account <child> (<SID>)`; `Get-Process wyt-helper` shows it with owner = the child (`-IncludeUserName`), no console window. |
| HI-5 | No helper for session 0 / logon screen | Reboot, stay at the logon screen | No `wyt-helper` process, no `Launched` event; `wyt-service` keeps running. |
| HI-6 | Verified account in `/v1/rx` | With the child logged on, read the rx body on the server (or `wyt-service.log` debug) | `account.sid` and `account.name` equal `whoami /user` of the child, not the SYSTEM account. |
| HI-7 | Spoof attempt | As the child, run a copy of `wyt-helper` patched (or a script using `NamedPipeClientStream`) that sends `Hello` with the parent's SID/name and session id 0 or the parent's session | Service logs `claimed session ... but the OS says ...: using the OS values`; `/v1/rx` still carries the child's SID; nothing is shown in the parent's session. A script that skips `Hello` and sends other data is dropped after the log line `before Hello`. |
| HI-8 | Helper killed by the child | `Stop-Process wyt-helper` as the child (Task Manager), repeat 6 times quickly | Respawned each time (first at once, then after 2, 4, 8 ... s, capped at 60 s); after 30 s of stability the delay resets. The service never crashes. While no helper is connected nothing is sampled (log: `no interactive account`). |
| HI-9 | Dialogs reach the child's session | Give the child a limit with 0 s left and an open Notepad | The helper writes `TIME UP: ...` (placeholder: look in the helper's stderr/attached debugger; real dialogs are P3-9); after the grace period Notepad gets `WM_CLOSE` from the helper (`CloseWindow`), not from the service. |
| HI-10 | Fast user switching | Child logged on, switch user to the parent (Win+L, "Switch user"), log on as parent | Child session shows `Disconnected`: its helper stays alive (no respawn storm). Parent session gets its own helper; tracked account follows the console session (parent) and returns to the child after switching back. Child's dialog never appears on the parent's desktop. |
| HI-11 | RDP | RDP in as the child while another user is on the console, then close the RDP window without logging off | Helper starts in the RDP session; after disconnect it keeps running (state Disconnected). The tracked account is the console user while one is logged on, otherwise the lone active RDP user. Known limit: one tracked account at a time. |
| HI-12 | Logoff | Child logs off | `SessionGone` / the helper exits; no new helper is started for the session while it has no user; the id reused by the next logon gets one at once. |
| HI-13 | Service restart | `sc stop` / `sc start` with the child logged on | The old helper sees the pipe close and exits; the new service starts one fresh helper (`Get-Process wyt-helper` count is 1 afterwards, never 2). If the service is down when a helper starts, it retries every 2 s. |
| HI-14 | Helper path | Set `helper_path` to a non-absolute path / a missing file | `LaunchFailed` logged with a backoff; service keeps running. Make sure `helper_path` points into a folder the child cannot write to (`icacls`). |
| HI-15 | `win_token` | Run the helper as the child and as an admin | `Hello` log line shows the right pid, session id and SID of that user. |

## Helper windows and sounds (P3-9), real Windows PC

None of this was run: `crates/helper/src/win.rs` was only type-checked and linted for
`x86_64-pc-windows-gnu`. The text, ordering and show/destroy rules are unit-tested in
`crates/helper/src/{format,dialog}.rs`. Drive the helper by hand with a fake service (or through
the real service as in HI-9). `--show-errors` is what the service must pass when the config has
`disable_enforcement` (CB-014); wiring that flag into the helper launch is still open.

| # | What | CB ids | Steps | Expected |
|---|---|---|---|---|
| UI-1 | Time-low window | CB-138, CB-051 | Send `ShowWarning` with one row | Window `Wasted Youth Tracker <ver> - Time Low` at about X42 Y42, caption `Time is low for:`, `Limit`/`Title` table, always on top, does **not** steal the focus from the app being typed into; one 523 Hz beep of 0.5 s |
| UI-2 | Time-low destroy | CB-055 | Then send `ShowWarning` with no rows | Window disappears; no sound |
| UI-3 | Time-up window | CB-139, CB-047, CB-057 | Send `ShowTimeUp` with two rows | Window `... - Time Up`, `Time is up for:`, both rows listed, horizontally centred near the top, always on top, no focus steal; three 1000 Hz beeps |
| UI-4 | Time-up replace and destroy | CB-056, CB-057 | Send `ShowTimeUp` again with a different row, then with no rows and no message | The window is replaced (one window only), beeps again; the empty message closes it |
| UI-5 | Offline notice | CB-109 | `ShowTimeUp` with no rows and a message | Window with the message and no table; three beeps |
| UI-6 | Status window | CB-140, CB-144, CB-135..137 | `ShowStatus` with 3 limits (one locked, one without a title, two sharing a name) and then with 25 rows | Columns Lock/Limit/Title/Now Left/Current Slot/Next Slot/Total Left, `L` on the locked row, `H:MM:SS` times, titled rows first by name, untitled last; shared names both present; 20 rows visible, scrollbar for the rest; normal window (not on top), takes focus, silent |
| UI-7 | OK / Enter / Escape | CB-146 | For each window: click OK, press Enter, press Esc, click the title-bar X | The window closes each time; the helper keeps running and the next `Show*` works |
| UI-8 | Error window gate | CB-014, CB-147, CB-143 | Start the helper without `--show-errors`, send `ShowError` | Nothing on screen, text on stderr. Restart with `--show-errors`: always-on-top `... - Error` window with the text and a 2000 Hz beep of 1 s |
| UI-9 | Long/odd text | CB-037 | Title with 200 characters, with `&`, with non-Latin letters (e.g. `Ж`, `日本`) | Table readable (window width capped, text scrolls); `&` shown literally in the table; Unicode intact in the edit control. Note the fixed-font cell size estimate (8x16) against the real font at 125 %/150 % DPI: text must not be clipped |
| UI-10 | Sounds muted | CB-141..143 | Mute the system sound scheme / set volume to 0, then unmute | Beep tones follow the speaker volume, not the Windows sound scheme; if a machine has no beep device nothing crashes (the helper just stays silent) |
| UI-11 | Sound blocks UI? | CB-142 | Send `ShowTimeUp` then `ShowStatus` immediately | Status appears at once, while the beeps are still playing (they run on their own thread) |
| UI-12 | Child cannot kill the UI by closing | CB-146 | Close every window, then send another `ShowWarning` | New window appears (the helper recreates it) |

## Offline queue and cached enforcement (P3-10), real Windows PC

The queue and cache logic is unit tested on Linux against in-memory stores
(`crates/service/src/queue.rs`, `crates/service/tests/offline.rs`, `crates/core/src/limit_cache.rs`) and the flush
runs end to end against the production server image (`e2e/run.sh`, "offline" step). What no Linux run can show is
below. Use the installed service against a dev server; stop and start the server's web container to simulate
an outage. `queue.bin` and `limits.bin` live in `C:\ProgramData\WYT`.

| # | What | CB ids | Steps | Expected |
|---|---|---|---|---|
| OF-1 | DPAPI protection of the files | CB-210 | With the server stopped, let the child open a window titled `SecretTitle123` for a few samples. Look at `queue.bin` and `limits.bin` as Administrator (`Format-Hex`, or `Select-String SecretTitle123`) | No readable title in either file (DPAPI blob); sizes grow with samples |
| OF-2 | ACL | CB-210 | `icacls C:\ProgramData\WYT\queue.bin`; try to open it as a standard user | Only SYSTEM and Administrators; the standard user is denied |
| OF-3 | Flush after a real outage | CB-212 | Stop the server for 5 minutes with the child active, start it again | Within about one sample interval the dashboard shows the activity of the outage (right times, once); `queue.bin` drops to an empty state; the log shows "sent N queued sample(s)" |
| OF-4 | Reboot while offline | CB-213, CB-202 | With the server down, reboot the PC, log on, open a game that was near its limit | The service starts, loads both files (DPAPI machine scope survives the reboot), keeps enforcing from the cache without waiting for the server, and the queue keeps growing |
| OF-5 | Enforcement from the cache | CB-202, CB-205 | Child has 2 minutes left on a limit; stop the server; keep the game open | The time-low and time-up dialogs appear on the child's desktop from the cached numbers; the window is closed when the cached time runs out, **not** at the offline grace period; a window with time left stays open for longer than `offline_grace_period_seconds` |
| OF-6 | Unknown window offline | CB-204 | Server stopped; open a program never used before | It is left alone for `offline_grace_period_seconds`, then the "server is unreachable" notice and close |
| OF-7 | Corrupt files | CB-215 | Stop the service, overwrite `queue.bin` and `limits.bin` with random bytes, start it | The log says the queue/cache are corrupt and empty ones are used; the service keeps running and enforcing |
| OF-8 | Upgrade keeps the backlog | CB-213 | Queue some samples (server down), upgrade the MSI in place, start the server | The queued samples still arrive after the upgrade (the files are not owned by an MSI component) |
| OF-9 | Standby | CB-202 | Child's game open, server down, put the PC to sleep for 30 minutes, wake it | Cached remaining time shrinks by at most 120 s for the whole gap (not by 30 minutes) |
