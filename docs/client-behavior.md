# AHK client behavior specification (P3-1)

Source of truth: `client/Wasted Youth Tracker.ahk` (v0.1.1, 651 lines, "the AHK file") and
`client/snippets/ShutdownTime.ahk`. AutoHotkey is never installed or run; everything below is read from
source. Line references (`L123`) refer to the AHK file unless prefixed `SD:` (ShutdownTime snippet).

This is the parity target for the Rust client (see `docs/IMPROVEMENT-PLAN.md`, phase P3). Each behavior is
turned into a numbered test case (`CB-nnn`) in section 8. Quirks the Rust client must **not** copy are
flagged "resolve, don't copy" and collected in section 9.

Sections:
1. Startup, globals and config defaults
2. Sampling and window enumeration (`GetAllWindows`)  *(P3-1.1)*
3. Limit status flow (`DoTheThing`)  *(P3-1.2)*
4. Termination (`DoomWindow`, `TerminateWindow`, `TerminateProcess`)  *(P3-1.3)*
5. Offline handling and error reporting  *(P3-1.4)*
6. GUIs and sounds  *(P3-1.5)*
7. `ShutdownTime` snippet (#52)  *(P3-1.5)*
8. Test cases `CB-nnn`  *(P3-1.6)*
9. AHK TODOs: resolve, don't copy  *(P3-1.6)*

## 1. Startup, globals and config defaults

Startup order (L1-L74):

1. `INI_FILE = %USERPROFILE%\wasted.ini` (L2-L3). `APP_NAME = "Wasted Youth Tracker 0.1.1"` (L5).
   `LOGFILE = %TEMP%\wasted.log` (L6).
2. `LAST_ERROR` is initialised from the **last line** of the log file, empty if none (L7, `GetLastLogLine` L553).
   Consequence: an error that happened before a restart is reported to the server on the first request.
3. Read INI (L8-L11): `[server] url, username, password`, `[account] user`. Missing keys yield the literal
   string `ERROR` (AHK `IniRead` default; not handled by the script) -- see section 9.
4. Register `OnError("LogErrorHandler")` (L13): any uncaught runtime exception is logged and shown (section 5);
   the script keeps running (L529-L530).
5. State initialised (L21-L33): `LAST_SUCCESSFUL_REQUEST = now` (startup counts as online, so the offline grace
   period applies from start), `NUM_CONSECUTIVE_FAILED_REQUESTS = 0`, `LAST_REQUEST_DURATION_MS = 0`,
   empty `DOOMED_WINDOWS`, `DOOMED_PROCESSES`, `WARNED_LIMITS`.
6. Defaults (L35-L63), then `RequestConfig()` (L65) overrides them once, **at startup only** (never refreshed):

| Key | Default | Meaning | Line |
|---|---|---|---|
| `sample_interval_seconds` | 15 | pause between samples ("KEEP IN SYNC WITH SERVER") | L39 |
| `grace_period_seconds` | 30 | time before a doomed window is closed | L43 |
| `kill_after_seconds` | 10 | time `WinClose` may take before the process is killed | L46 |
| `ignore_processes` | `explorer.exe`, `AutoHotkey.exe`, `Wasted Youth Tracker.exe`, `LogiOverlay.exe` | process names never reported/closed | L49-L54 |
| `watch_processes` | empty map (name -> synthetic title) | windowless processes to include | L57 |
| `offline_grace_period_seconds` | 60 | offline time before dooming everything | L60 |
| `disable_enforcement` | 0 | debug: do not close/kill, show tray icon | L63 |

7. `DetectHiddenWindows, Off` (L68): hidden windows are not enumerated.
8. Tray icon hidden unless `disable_enforcement` is truthy (L73-L74).
9. Main loop (L503-L508): forever { `DoTheThing(false)` under `Critical`; sleep
   `sample_interval_seconds * 1000` ms }. The first sample happens immediately after config load. Everything
   after the loop (helpers, GUI labels, hotkeys) is still defined because AHK registers functions, labels and
   hotkeys at load time.
10. Hotkeys: `Ctrl+F12` = status window (L643-L645, section 6); `Ctrl+Shift+F12` = debug dump (L649-L651).

### 1.1 Config fetch (`RequestConfig`, L463-L500)

`GET <url>/cfg/?user=<USER>` with HTTP basic auth (L465-L468, `OpenRequest` L410-L414). Response is a
line-oriented key/value list: `key\nvalue\nkey\nvalue...` split on `\n` (L470).

- Odd number of lines => `Exception("Failed to read config ... (failed to parse response)")` (L471-L473);
  non-200 => exception `HTTP <status>: <text>` (L416-L419). Either is caught, logged **with GUI** (L475), and
  defaults stay in force.
- For each pair (L480-L497):
  - key starts with `watch_process` (prefix match, so `watch_process1`, `watch_process_x` ...): value must
    match `=[^=]+$` (the **last** `=` and at least one non-`=` char after it). `name = trim(left part)`,
    `title = trim(right part)`, `CFG[watch_processes][name] = title`. Otherwise add
    `Ignoring invalid value for option <k>: '<v>'` to the error text (L483-L491).
  - key starts with `ignore_process` (prefix match): `CFG[ignore_processes][v] = 1`. Note the value is **not
    trimmed** and is **added** to the built-in defaults (the defaults cannot be removed) (L492-L493).
  - anything else: `CFG[k] = v` as a raw string (L495). No type validation: a non-numeric
    `grace_period_seconds` would corrupt timer arithmetic -- resolve, don't copy.
- All accumulated per-option errors are logged together once, with GUI, after the loop, joined by newlines with
  the leading newline removed (L498-L499).

## 2. Sampling and window enumeration (`GetAllWindows`, L139-L189)

Called once per sample from `DoTheThing` (L195) and from the debug dump (L584).

Output: map `title -> {ids: [window ids], name: process name, pid?: number}` (L139-L154).

### 2.1 Regular windows (L157-L174)

1. `WinGet ids, List`: all top-level windows visible to AHK. Because `DetectHiddenWindows` is Off (L68),
   hidden windows are skipped.
2. For each `id`: `rootID = GetAncestor(id, GA_ROOTOWNER = 3)` (L162). The root **owner** is used so that child
   dialogs ("Open File") collapse into their owning application window.
3. `rootTitle = WinGetTitle(rootID)`; `processName = ProcessName(id)` (note: the process of the *original* id,
   not of the root; L163-L164).
4. Window is included iff `rootTitle` is non-empty **and** `processName` is not in `ignore_processes`
   (L165). The ignore lookup is an exact, associative-array key match; AHK associative keys are
   case-insensitive for strings, so `Explorer.EXE` also matches (verify by AHK docs: string keys are
   case-insensitive; the Rust client must compare case-insensitively).
5. Grouping (L168-L172): entries are keyed by `rootTitle`. First window with a title creates
   `{ids: [rootID], name: processName}`; later windows with the same title append their `rootID` to `ids`.
   The stored `name` is that of the **first** window seen for the title ("for debugging" only).
   Duplicate `rootID`s are possible (several owned windows share one root) and are **not** de-duplicated -- 
   resolve, don't copy: the Rust client should de-duplicate ids per title.

Because the same title may belong to different processes (two Notepad windows, or two programs with the same
title), the title is the unit that limits match on; ids are the unit that is closed.

### 2.2 Watched processes (L175-L187)

For each `(name, title)` in `watch_processes`: if a process named `name` exists (`Process, Exist`, which returns
the PID of the first match, 0 if none):

- no entry yet for `title` => create `{ids: [], pid: <pid>, name: <name>}` (L180).
- entry already exists (e.g. a real window has this exact title) => only set `pid` on it (L184); `ids` and
  `name` are preserved.

If the process does not exist nothing is added. Only the first PID is tracked if several instances exist.

### 2.3 Request payload built from the sample (L197-L203)

- Iteration over the `windows` map defines the order. AHK iterates associative arrays in **sorted key
  order**, so titles are sent sorted (case-insensitive, then by code point). Test expectations must not depend
  on any other order.
- Body is `USER "\n" LAST_ERROR windowList` where each title is prefixed with `\n` (L198-L210): i.e.
  `<user>\n<last_error>\n<title1>\n<title2>...`. Line 1 = user, line 2 = last error (empty line when none),
  lines 3.. = titles. A title containing a newline would corrupt the protocol -- resolve, don't copy
  (strip/replace newlines).
- `indexToTitle` keeps the same order so the response's section 2 (one line per title, same order) can be
  mapped back (L199-L202, L247).
- Zero windows => body is `<user>\n<last_error>`.
- Request: `POST <url>/rx/`, synchronous, basic auth (L207-L210). Sync means a hanging server blocks the sampler;
  no explicit timeout is set -- resolve, don't copy.
