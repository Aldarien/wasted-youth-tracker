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

## 3. Limit status flow (`DoTheThing`, L194-L299)

Runs under `Critical` (no interleaving) from the main loop (`showStatusGui=false`) or from the `Ctrl+F12`
hotkey (`showStatusGui=true`, L516-L525). Steps:

1. Sample windows (section 2) and send the request (L207-L210). On success (`CheckStatus200`, L211):
   `LAST_REQUEST_DURATION_MS = A_TickCount delta`, `LAST_SUCCESSFUL_REQUEST = now`, `LAST_ERROR = ""`
   (the error was reported), `NUM_CONSECUTIVE_FAILED_REQUESTS = 0` (L212-L215).
   Any exception (network error, non-200) => `NUM_CONSECUTIVE_FAILED_REQUESTS++`, call `HandleOffline`
   (section 5) and **return** (L216-L220). Note `LAST_ERROR` is cleared on HTTP 200 even when the response
   later turns out to be invalid.
2. Parse the response (L223-L256). Lines are split on `\n`. `section` starts at 1; a **completely empty line**
   increments `section` and is otherwise skipped (L232-L235).
   - Section 1 (limit lines): `id;locked;remaining;total;currentSlot;nextSlot;name`, split on `;` with at most
     7 parts so the name may itself contain `;` (L238). Stored by id (L239-L245). Fields are kept as raw
     strings; `locked` is truthy when non-empty and not `0` (L302).
   - Section 2 (title lines): the n-th non-empty line corresponds to the n-th sent title
     (`indexToTitle[index++]`); its content is a comma separated list of limit ids; for each id the title is
     appended to `limitsToTitles[id]` (L246-L254).
   - After parsing, if `section != 2` the response is "invalid": `LogError("Invalid response received from
     server:\n<body>", true)` and return, with **no enforcement this round** (L257-L260). `section == 1`
     means no blank separator line; `section >= 3` means a further blank line.
   - Server contract (`server/src/Application/Service/RxService.php`, `buildResponse`): limit lines, one blank
     line, then one line per title with comma-joined limit ids, all joined by `\n`. A title that matches no
     limit would produce an empty line; the AHK parser treats that as a section break (`section` becomes 3, the
     whole response is rejected) and shifts later indexes. Resolve, don't copy: the Rust parser must read
     section 2 positionally and treat a blank title line as "no limits" (check `ClassificationResult` for whether
     the server can emit one).
3. Classify every limit (L266-L291), iterating limits in id order (AHK sorted key order), `remaining` compared
   numerically:

   | Condition | Effect |
   |---|---|
   | `remaining <= 0` ("time up") | for each title mapped to the limit: add `[limit, title]` to `timeUp`; call `DoomWindow(windows[title], title)`; OR its result into `newlyDoomed` |
   | `0 < remaining <= 300` ("time low") | for each title mapped to the limit: add `[limit, title]` to `timeLow`; if `WARNED_LIMITS[id]` unset, set it and set `newlyWarned = true` |
   | `remaining > 300` | `WARNED_LIMITS.Delete(id)` (limit was increased; warn again next time it is low) |

   - The 300 s threshold is hard-coded (L279, TODO to make it a config option); both boundaries are inclusive.
   - A limit with no active titles adds nothing and dooms nothing, in both the up and low states. In the low
     state it is also **not** marked warned, so the warning appears later once a title becomes active
     (L262-L264, L280-L287).
   - A title mapped to N limits appears N times in `timeUp`/`timeLow` (L273-L274, intentional: the kid sees every
     limit to extend), but `DoomWindow` is idempotent per window id.
   - A title can be time-up for one limit and time-low for another; both lists get it and it is doomed.
   - `WARNED_LIMITS[id]` is only cleared when `remaining > 300`; a limit that goes low -> up stays marked.
4. GUIs (L293-L298): `ShowOrDestroyTimeLowGui(newlyWarned, timeLow)`, `ShowOrDestroyTimeUpGui(newlyDoomed,
   timeUp)`, then the status window when `showStatusGui` (section 6).
5. `limits` and `limitsToTitles` are local: only `WARNED_LIMITS`, `DOOMED_*` and the bound timers survive between
   samples. There is **no cache** of limits; enforcement uses only the latest successful response.

### 3.1 Enforcement timeline per doomed window

```
t0       sample says remaining<=0 for a title        -> DoomWindow, "Time Up" GUI + 3 beeps
t0+30s   (grace_period_seconds)   TerminateWindow    -> WinClose, wait up to 10 s
t0+40s   (+kill_after_seconds)    window still there -> Process Close (kill)
```

Re-sampling during the grace period does not restart the timer (the id is already in `DOOMED_WINDOWS`).

## 4. Termination (`DoomWindow` L437-L461, `TerminateWindow` L94-L126, `TerminateProcess` L128-L137)

### 4.1 `DoomWindow(window, title)` -> bool newlyDoomed

- For each window id in `window.ids`: if not in `DOOMED_WINDOWS`, add it, set `newlyDoomed`, and arm a
  **one-shot timer** `TerminateWindow(id, title)` after `grace_period_seconds * 1000` ms (L441-L448). The timer
  binds the doomed `title` (`""` for offline dooming).
- If `window.pid` is set (watched process) and the pid is not in `DOOMED_PROCESSES`: add it, set `newlyDoomed`,
  arm `TerminateProcess(pid)` after `(grace_period_seconds + kill_after_seconds) * 1000` ms (L450-L459), i.e. the
  kill lands when a window kill would.
- Returns true iff at least one new id or pid was doomed.

### 4.2 `TerminateWindow(id, title)`

1. If `title != ""` read the window's **current** title; if `title == ""` skip the check (L95-L99).
2. Terminate only if `currentTitle == title` (L100; AHK `==` is case-sensitive). Rationale (L90-L93): browsers
   keep the id but change the title when the tab changes, so a mismatch means "the user moved on; don't close
   the new tab". A destroyed window reads as an empty title and so mismatches (no action). With `title == ""`
   (offline) the check always passes and `WinClose` on a missing id is a no-op.
3. If `disable_enforcement`: show the debug GUI `enforcement disabled: close/kill '<title>' (<id>)` and do
   nothing else (L101-L104).
4. Otherwise `WinClose ahk_id <id>` waiting up to `kill_after_seconds` (L110). If the window still exists
   (L111), re-read its PID and `Process Close <pid>` (kill) (L120-L121). (A first PID read at L106 is unused.)
5. **Always** remove `id` from `DOOMED_WINDOWS` (L125), including on title mismatch. If the window is still
   over its limit it is re-doomed at the next sample (a new grace period and GUI follow).

Resolve, don't copy (L112-L119, TODO): killing the reported PID can hit a shared host process (UWP
"Application Frame Host") and non-ignored system/driver processes; the `WinClose` wait blocks the single AHK
thread; an app that only shows a "save?" prompt counts as not closed (L107-L109). The Rust client should resolve
the real owning process, refuse protected/system processes, post `WM_CLOSE`, wait, then terminate.

### 4.3 `TerminateProcess(pid)`

If `disable_enforcement`: debug GUI `enforcement disabled: kill process <pid>`; otherwise `Process Close <pid>`
(L128-L136). Always remove `pid` from `DOOMED_PROCESSES` (L136). No title check.

### 4.4 Interaction with the sampler

Timers run on the same pseudo-thread scheduler as the main loop, so a termination can fire between samples
(`Critical` covers only `DoTheThing`). The Rust client models this as a clock-driven state machine (P3-4.1).

## 5. Offline handling and error reporting

### 5.1 `HandleOffline(exception, windows)` (L421-L435)

Called on any failed `/rx` request (L218).

1. `LogError(ExceptionToString(exception), false)`: always logged, silently (no GUI) (L424).
2. `offlineSeconds = now - LAST_SUCCESSFUL_REQUEST` (L425).
3. If `NUM_CONSECUTIVE_FAILED_REQUESTS >= 2` **and** `offlineSeconds > offline_grace_period_seconds` (strictly
   greater, default 60) (L426): `DoomWindow(window, "")` for **every** sampled window (title `""` => no title
   re-check at kill time). If any was newly doomed: error GUI `Server is unreachable, please close all
   programs!` + `SoundTimeUp()` (L427-L433). Note the error GUI also plays `SoundError` (section 6).
4. Otherwise nothing happens, which covers: a single failure (standby/hibernate resume, L22-L23), and a short
   outage within the grace period.
5. Because `LAST_SUCCESSFUL_REQUEST` starts at launch time (L21), a client that cannot reach the server at boot
   gets the grace period measured from process start.
6. The windows doomed are those of the current sample (ignore-listed processes were already excluded by
   `GetAllWindows`; watched processes are doomed via their `pid`). While offline each sample repeats step 3 and
   the GUI/sound only appear when something is newly doomed (no repeat per sample).
7. When the server comes back, `DoTheThing` proceeds normally. Already armed offline timers still fire (title
   `""`), so windows doomed offline are closed even if the server then says there is time left -- resolve, don't
   copy: cancel offline dooms when connectivity returns.
8. Not enforced offline: limits are not cached. **Resolved in the Rust client (P3-10)**: the last answers are cached and enforced while offline, and unsent samples are queued and flushed after reconnect; see section 8.8 (CB-200..CB-216).

### 5.2 `LogError(message, showGui)` (L540-L551)

1. Prefix: `yyyyMMdd HHmmss` (local time, `FormatTime`) + space + `USER` + space + message (L542-L543).
2. `LAST_ERROR = message` with each run of `\r`/`\n` characters replaced by ` // ` (L544). This is the single
   line later sent to the server as line 2 of the next `/rx` body.
3. Log reset: `FileGetSize` is called with unit `K`, so `filesize` is in KiB and `> 1024` means the file is
   larger than 1 MiB (L545-L547). If so the file is **deleted** (the whole log is lost, not rotated).
   Resolve, don't copy: bounded rotation with a defined size.
4. Append `LAST_ERROR` plus `\n` to `%TEMP%\wasted.log` (L548).
5. If `showGui`: error GUI with `Please get your parents to look at this error:\n<message>\nFull details logged to
   <LOGFILE>` (message here is the multi-line prefixed message, not `LAST_ERROR`) (L549-L550).

Which calls show a GUI: config fetch failure (L475), config option errors (L499), invalid `/rx` response (L258),
uncaught exceptions via `LogErrorHandler` (L528). Offline failures do not (L424).

### 5.3 `GetLastLogLine` / "last log line" (L553-L560)

Reads the log file line by line, returns the last line (`""` if the file is missing/empty). It runs once at
startup (L7) so the previous run's last error (which may or may not have been delivered) is re-sent once. It
reads the whole line including the timestamp prefix. A final empty line does not count if the file ends with
`\n`, because `Loop, Read` yields no trailing empty record.

### 5.4 `ExceptionToString` and the global handler (L527-L538)

`ExceptionToString(e) = e.Line + " " + e.Message [+ " (" + e.Extra + ")" when Extra set]`. Note: for
exceptions created by `Exception("...")` in the script the `Line` is the AHK line number. The Rust client has no
line numbers; use module/function names instead.

`LogErrorHandler`: log with GUI, return 1 so the script continues (no `ExitApp`).

### 5.5 Delivery of the error to the server

`LAST_ERROR` is sent on each sample until a request returns HTTP 200; then it is cleared (L214). Only the most
recent error is retained. Server side: `RecordActivityService->execute($userId, $lastError, ...)`.

## 6. GUIs and sounds

AHK GUI names: `Status`, `TimeLow`, `TimeUp`, `Error`, `Debug`. Re-creating a named GUI replaces the previous
instance. All titles are `"<APP_NAME> - <title>"` (L380).

### 6.1 Sounds (L391-L403) -- `SoundBeep freq, ms` (blocking)

| Function | Pattern | Used by |
|---|---|---|
| `SoundTimeLow` | 523 Hz x 500 ms, once | TimeLow GUI |
| `SoundTimeUp` | 1000 Hz x 500 ms, three times | TimeUp GUI, offline dooming |
| `SoundError` | 2000 Hz x 1000 ms, once | Error GUI |

### 6.2 Time table GUI (`BuildTimeGui`, L377-L389)

Rows come from `[limit, title]` pairs. Columns: `Lock | Limit | Title | Now Left | Current Slot | Next Slot |
Total Left` (L312). A row is `["L" if locked else "", name, title, FormatSeconds(remaining), currentSlot,
nextSlot, FormatSeconds(total)]` (L301-L309). Visible rows `min(20, count)`. Column widths 20/100/300/60/100/
100/60 (L319-L327). Window width 760. An optional message line is shown above the list; an `&OK` button closes it
(`<Gui>GuiOK`/`<Gui>GuiEscape` labels, L616-L639).

`FormatSeconds(s)` (L77-L88): sign `-` for negative; `H:MM:SS` with unpadded hours and two-digit minutes and
seconds; hours may exceed 24 (`100:00:00`). Floor division. E.g. `0 -> 0:00:00`, `-5 -> -0:00:05`,
`3661 -> 1:01:01`. Non-integer values are not expected (`{:i}`).

### 6.3 TimeLow (`ShowOrDestroyTimeLowGui`, L353-L363)

- `timeLow` empty => **destroy** the GUI (L354-L357).
- `timeLow` non-empty but `newlyWarned == false` => leave as is (no re-show, no sound) (L358-L359).
- Otherwise build `TimeLow` (title "Time is almost up", message `Your time is almost up for:`, one bullet per title, `AlwaysOnTop`; worded for a child, a deliberate change from the AHK table), show at `X42 Y42`
  without activating, play `SoundTimeLow` (L360-L362).

### 6.4 TimeUp (`ShowOrDestroyTimeUpGui`, L365-L375)

- `timeUp` empty => destroy the GUI (L366-L369).
- `timeUp` non-empty but `newlyDoomed == false` => leave as is (L370-L371).
- Otherwise build `TimeUp` (title "Time is up", message `Your time is up for:`, one bullet per title, an "Ask for more time" button, `AlwaysOnTop`; worded for a child), show at `xCenter Y42` without
  activating, play `SoundTimeUp` (L372-L374).

Quirk: when the doomed window closes, the TimeUp GUI persists until the next sample finds `timeUp` empty
(L366), which happens when no title is left for an exhausted limit.

### 6.5 Status window (`ShowStatus` L516-L525, `ShowStatusGui` L329-L351)

Hotkey `Ctrl+F12`. First shows a placeholder GUI `Status - Requesting...` (`Requesting status, please wait...`,
L518-L522), then runs `DoTheThing(true)`, which on success rebuilds the `Status` GUI (non-modal, not always on
top, `Gui, Show`). The status GUI is **not** shown with a title row when offline: the placeholder stays. Rows:
limits sorted by **name** (collisions: later limit with the same name overwrites the earlier one; resolve, don't
copy), first all `(limit, title)` pairs for limits that have active titles, then limits without active titles
as `(limit, "")` at the bottom (L330-L347). Window title `<APP_NAME> - Status`, no message line.

### 6.6 Error GUI (`ShowErrorGui`, L562-L571)

`AlwaysOnTop`, title `<APP_NAME> - Error`, read-only edit 700 wide with the text, `&OK` focused (no text
selection), plays `SoundError`. A later error replaces the earlier one.

### 6.7 Debug GUI and dump (`ShowDebugGui` L573-L580, `DebugShowStatus` L582-L612)

`Ctrl+Shift+F12`. Dump text lines: each window `title=<t> ids=<id1/id2> name=<proc>`; `----- warned limits`
(`warned: <id>`); `----- doomed windows` (`doomed: <id>`); `----- doomed processes`; `----- watched processes`
(`process: <name> -> <title>`); `----- ignored processes` (`process: <name>`); `Last successful request:
<FormatSeconds(now-last)> ago, duration <ms>ms`; `Log file: <path>`; `Last error: <LAST_ERROR>`.
Equivalent Rust: a diagnostic dump (service IPC / helper), not security-relevant.

## 7. `ShutdownTime` snippet (`client/snippets/ShutdownTime.ahk`, issue #52)

Not wired into the main script (a snippet). `ShutdownTime()`:

1. `RegRead HKLM\SYSTEM\CurrentControlSet\Control\Windows\ShutdownTime` (`REG_BINARY`, 8 bytes, AHK returns it as
   a hex string) (SD:6).
2. Convert the 16 hex digits to an 8-byte little-endian `FILETIME` (SD:7-8).
3. Result `epochSeconds = FILETIME / 10_000_000 - 11644473600` (100 ns ticks since 1601-01-01 to Unix epoch)
   (SD:11-12).
4. Intent (TODO, SD:2-4): send this timestamp to the server; if the newest activity log entry is more than "a few
   minutes" older than the last shutdown, the machine crashed or the client was terminated, and the parents
   should be alerted. Not implemented; the algorithm and threshold are undefined -- resolve, don't copy
   (define the threshold and the wire field in the v1 protocol; P3-9/P3-10).
5. Edge cases: value missing => `RegRead` leaves an empty string and the loop would produce zeros => a timestamp
   of `-11644473600`; the Rust version must return `None`.
6. The Rust service can use the Windows event log / service-stop events as an alternative; the registry value
   is only written on a clean shutdown.

## 8. Test cases (`CB-nnn`)

Conventions: "Input" is the state/stimulus, "Expected" the observable result of one sample or timer firing.
`G`=`grace_period_seconds` (30), `K`=`kill_after_seconds` (10), `O`=`offline_grace_period_seconds` (60). Times are
seconds on an injectable clock. "AHK" gives the source line(s) the case is derived from. Cases marked **[quirk]**
document AHK behavior the Rust client intentionally changes (see section 9); they are kept so the decision is
explicit, and the Rust tests assert the *resolved* behavior given in the Expected column.

### 8.1 Startup and config (section 1)

| ID | Input | Expected | AHK |
|---|---|---|---|
| CB-001 | No config from server | `sample_interval=15, grace=30, kill_after=10, offline_grace=60, disable_enforcement=0, watch={}` | L39,L43,L46,L57,L60,L63 |
| CB-002 | No config from server | ignore set is exactly `explorer.exe, AutoHotkey.exe, Wasted Youth Tracker.exe, LogiOverlay.exe` (Rust: the Rust binary names replace the AHK ones) | L51-L54 |
| CB-003 | Config `grace_period_seconds\n45` | `grace=45`; other defaults unchanged | L495 |
| CB-004 | Config `ignore_process\nfoo.exe` | ignore set = defaults + `foo.exe` | L492-L493 |
| CB-005 | Config key `ignore_process2` (prefix match) | treated as ignore entry | L492 |
| CB-006 | Config `watch_process1\nspotify.exe=Spotify` | `watch[spotify.exe]="Spotify"` | L483-L488 |
| CB-007 | Config `watch_process\n a.exe = My Title ` | name and title trimmed: `a.exe` -> `My Title` | L486-L487 |
| CB-008 | Config `watch_process\na=b=c` | last `=` splits: name `a=b`, title `c` | L484-L488 |
| CB-009 | Config `watch_process\nnoequals` | entry ignored; one error line `Ignoring invalid value for option watch_process: 'noequals'`, logged with GUI | L489-L490,L498-L499 |
| CB-010 | Config with 2 invalid watch values | one `LogError` call with the two messages joined by `\n` | L498-L499 |
| CB-011 | Config response has an odd number of lines | defaults kept; error `...failed to parse response` logged with GUI | L471-L475 |
| CB-012 | Config request returns HTTP 500 | defaults kept; `HTTP 500: <text>` logged with GUI | L416-L419,L475 |
| CB-013 | Config fetched OK | fetched once at startup; never refetched later | L65 |
| CB-014 | Config `disable_enforcement\n1` | tray icon shown; terminations are replaced by debug GUI | L73-L74,L101-L104 |
| CB-015 | Startup, log file with last line `X` | first `/rx` body line 2 is `X` | L7,L210 |
| CB-016 | Startup, no log file | first `/rx` body line 2 is empty | L553-L560 |
| CB-017 | Startup | first sample runs immediately, then every `sample_interval_seconds` | L503-L507 |
| CB-018 | Startup, server down | no dooming until `now - start > O` | L21,L426 |
| CB-019 | Unknown config key `foo\nbar` | stored as raw string, no error | L495 |

### 8.2 Sampling and enumeration (section 2)

| ID | Input | Expected | AHK |
|---|---|---|---|
| CB-020 | One visible window "Notepad", process `notepad.exe` | `windows = {"Notepad": ids=[1], name=notepad.exe}` | L157-L172 |
| CB-021 | Window with empty title | excluded | L165 |
| CB-022 | Window of process in ignore set | excluded; name compare is case-insensitive | L165 |
| CB-023 | Hidden (non-visible) window | excluded | L68 |
| CB-024 | Dialog "Open File" owned by window "Editor" | reported as title "Editor" (root owner), not "Open File" | L160-L163 |
| CB-025 | Two windows, same title | one entry, `ids=[a,b]` | L168-L172 |
| CB-026 | Two owned windows resolving to the same root | `ids` contains the root once (Rust fix) **[quirk]** | L171 |
| CB-027 | Same title from two different processes | `name` = process of the first seen | L169 |
| CB-028 | Root title non-empty but the dialog's own title empty | still included under root title | L163,L165 |
| CB-029 | Watched `a.exe` -> "A", process running, no window titled "A" | entry "A": `ids=[], pid=<pid>, name=a.exe` | L176-L181 |
| CB-030 | Watched process not running | no entry | L177 |
| CB-031 | Watched process running, a real window already titled "A" | entry keeps `ids` and `name`, gains `pid` | L182-L185 |
| CB-032 | Several instances of a watched process | one PID (the first) | L177-L180 |
| CB-033 | Watched process is also in ignore set | still injected (ignore applies to windows only) | L165,L176 |
| CB-034 | Windows "b", "A", "c" | request titles sent in sorted key order `A, b, c` (case-insensitive) | L200-L202 |
| CB-035 | Request body for user `kevin`, last error `E`, titles `A`,`B` | `kevin\nE\nA\nB` | L210 |
| CB-036 | No windows, no last error | body `kevin\n` | L198-L210 |
| CB-037 | Title containing `\n` | newline replaced/stripped before sending (Rust fix) **[quirk]** | L198-L201 |
| CB-038 | Request | `POST <url>/rx/` with basic auth, synchronous | L207-L210,L412 |

### 8.3 Status flow (section 3)

| ID | Input | Expected | AHK |
|---|---|---|---|
| CB-040 | Response `1;0;600;3600;a;b;Games\n\n1` for title "Game" | limit 1 remaining 600, title "Game" -> limit 1; no GUI, nothing doomed | L231-L256,L288-L290 |
| CB-041 | Limit line `1;1;600;3600;s1;s2;Name;with;semi` | `name = "Name;with;semi"` | L238 |
| CB-042 | remaining = 300 | time low (inclusive) | L279 |
| CB-043 | remaining = 301 | not low; `WARNED_LIMITS[id]` cleared | L288-L289 |
| CB-044 | remaining = 1 | time low | L279 |
| CB-045 | remaining = 0 | time up, doom (inclusive) | L272 |
| CB-046 | remaining = -5 | time up, doom | L272 |
| CB-047 | Title "T" maps to limits 1 and 2, both time up | `timeUp` has 2 rows; window doomed once | L273-L278,L442 |
| CB-048 | Title "T" time-up on limit 1 and low on limit 2 | row in both `timeUp` and `timeLow`; doomed | L271-L287 |
| CB-049 | Limit time up, no active titles | nothing doomed, no GUI | L275 |
| CB-050 | Limit low, no active titles | no row, no warning, `WARNED_LIMITS` unchanged | L280-L287 |
| CB-051 | Limit low with titles, first time | `newlyWarned`, `WARNED_LIMITS[id]=1`, TimeLow GUI + 1 beep | L282-L285,L360-L362 |
| CB-052 | Limit low again next sample, same state | no re-show, no sound | L358-L359 |
| CB-053 | Low -> remaining raised to 600 -> low again | warned again (flag cleared at 600) | L289 |
| CB-054 | Limit low, a *new* title becomes active for an already-warned limit | no new warning (warn once per limit) | L282-L286 |
| CB-055 | `timeLow` becomes empty | TimeLow GUI destroyed | L354-L356 |
| CB-056 | `timeUp` becomes empty (no titles left exhausted) | TimeUp GUI destroyed | L366-L368 |
| CB-057 | New doom while TimeUp GUI visible | GUI rebuilt with all rows, 3 beeps | L372-L374 |
| CB-058 | `showStatusGui` true | Status window shown after classification | L297-L298 |
| CB-059 | Response with no blank line (`section==1`) | `Invalid response...<body>` logged **with GUI**; nothing doomed or warned | L257-L259 |
| CB-060 | Response with two blank lines (`section==3`) | same as CB-059 | L232-L235,L257 |
| CB-061 | Empty response body | `section==1`: invalid | L257 |
| CB-062 | Response lists title index beyond sent titles | empty title is used (`indexToTitle` out of range); Rust: ignore extra lines | L247 |
| CB-063 | Title line `1,2` | title appended to limits 1 and 2 | L248-L254 |
| CB-064 | Title with no limits sent as blank line | Rust: positional parse, no limits (AHK would reject, see section 9) **[quirk]** | L232-L235 |
| CB-065 | Limit id unknown to section 1 appears in section 2 | no effect (AHK iterates `limits` only) | L271 |
| CB-066 | Successful request | `NUM_CONSECUTIVE_FAILED_REQUESTS=0`, `LAST_SUCCESSFUL_REQUEST=now`, `LAST_ERROR=""` | L212-L215 |
| CB-067 | Non-200 response | counts as failure -> `HandleOffline` | L211,L216-L219 |
| CB-068 | Failed request | no parse, no enforcement this sample | L219 |
| CB-069 | Limits processed in ascending id order | rows in `timeUp`/`timeLow` follow limit order | L271 |
| CB-070 | `Ctrl+F12` while the loop is not sampling | shows placeholder GUI, then one extra `DoTheThing(true)` | L516-L525 |

### 8.4 Termination (section 4)

| ID | Input | Expected | AHK |
|---|---|---|---|
| CB-080 | Window id 5 titled "T" doomed at t=0 | timer armed for t=G | L443-L446 |
| CB-081 | Same id doomed again at t=15 | not re-armed, `newlyDoomed=false` | L442 |
| CB-082 | Two new ids for a title | both doomed, one timer each | L441-L448 |
| CB-083 | Watched pid doomed at t=0 | process kill timer at t=G+K | L450-L458 |
| CB-084 | Same pid doomed twice | one timer only | L452 |
| CB-085 | Window with ids and pid | both armed (window at G, process at G+K), `newlyDoomed=true` | L441-L459 |
| CB-086 | Timer fires, title unchanged, closes within K | window closed gracefully, no kill; id removed | L110-L111,L125 |
| CB-087 | Timer fires, window survives close wait | process killed at ~G+K | L110-L121 |
| CB-088 | Timer fires, title changed (browser tab) | no close; id removed from doomed set | L100,L125 |
| CB-089 | Timer fires, window already gone | no action, id removed | L100,L125 |
| CB-090 | Title compare | case-sensitive exact equality | L100 |
| CB-091 | Offline doom (`title=""`) | no title check; close happens regardless of title | L95-L99 |
| CB-092 | `disable_enforcement=1`, timer fires | nothing closed; debug GUI `enforcement disabled: close/kill '<title>' (<id>)` | L101-L104 |
| CB-093 | `disable_enforcement=1`, process timer fires | debug GUI `enforcement disabled: kill process <pid>`; pid removed | L129-L136 |
| CB-094 | Window re-appears over limit after its doom was cleared | re-doomed at next sample, new G | L125,L442 |
| CB-095 | Process timer fires | killed without title check; pid removed | L134-L136 |
| CB-096 | Killed pid belongs to shared host process | Rust: never kill shared/protected processes **[quirk]** | L112-L121 |
| CB-097 | `kill_after_seconds` = 0 | graceful close wait of 0, kill follows immediately if window remains | L110 |

### 8.5 Offline and errors (section 5)

| ID | Input | Expected | AHK |
|---|---|---|---|
| CB-100 | One failed request after success | logged silently, nothing doomed | L424,L426 |
| CB-101 | 2 consecutive failures, `offline <= O` | logged, nothing doomed (boundary: exactly 60 s not doomed) | L426 |
| CB-102 | 2 consecutive failures, `offline = O+1` | all sampled windows doomed with `title=""`; Error GUI `Server is unreachable, please close all programs!` + TimeUp beeps | L426-L433 |
| CB-103 | 10 consecutive failures but `offline <= O` | not doomed (both conditions needed) | L426 |
| CB-104 | `offline > O` but only 1 consecutive failure | not doomed | L426 |
| CB-105 | Failure N+1 with all windows already doomed | no new GUI/sound | L430 |
| CB-106 | Failure with new window opened since | only the new window doomed, GUI shown again | L428-L433 |
| CB-107 | Watched process during offline dooming | process doomed by pid | L450-L459 |
| CB-108 | Request succeeds after failures | counters reset, normal flow resumes | L212-L215 |
| CB-109 | Offline-doomed window, server returns with time left | AHK still closes at G (Rust: cancel) **[quirk]** | L443-L446 |
| CB-110 | Failed request message | `LogError("<line> <message> (<extra>)", false)` | L424,L533-L538 |
| CB-111 | `LogError("m", ...)` for user `kevin` at 2026-01-02 03:04:05 | line `20260102 030405 kevin m` appended + `\n` | L542-L548 |
| CB-112 | Message `a\r\nb\n\nc` | `LAST_ERROR = "<prefix> a // b // c"` (runs of CR/LF -> one ` // `) | L544 |
| CB-113 | `showGui=true` | Error GUI text `Please get your parents to look at this error:\n<message>\nFull details logged to <LOGFILE>` | L549-L550 |
| CB-114 | `showGui=false` | no GUI, no sound | L549 |
| CB-115 | Log file > 1 MiB | file deleted before append (Rust: rotate) **[quirk]** | L545-L548 |
| CB-116 | Log file <= 1 MiB | appended | L545-L548 |
| CB-117 | Log file with several lines | last line is returned in full | L553-L560 |
| CB-118 | Log file missing | `""` | L554-L559 |
| CB-119 | Error then next `/rx` succeeds | body line 2 contains it, then cleared | L210,L214 |
| CB-120 | Error then `/rx` fails | `LAST_ERROR` kept and resent | L216-L219 |
| CB-121 | Uncaught runtime error | logged with GUI, app keeps running | L13,L527-L531 |
| CB-122 | Error GUI shown | `SoundError` 2000 Hz/1000 ms | L570 |
| CB-123 | `ExceptionToString` with Extra | `<line> <msg> (<extra>)`; without: `<line> <msg>` | L533-L538 |

### 8.6 GUIs and sounds (section 6)

| ID | Input | Expected | AHK |
|---|---|---|---|
| CB-130 | `FormatSeconds(0)` | `0:00:00` | L77-L87 |
| CB-131 | `FormatSeconds(59)` / `(60)` / `(3599)` | `0:00:59` / `0:01:00` / `0:59:59` | L83-L87 |
| CB-132 | `FormatSeconds(3600)` / `(3661)` | `1:00:00` / `1:01:01` | L83-L87 |
| CB-133 | `FormatSeconds(360000)` | `100:00:00` (no day rollover) | L83 |
| CB-134 | `FormatSeconds(-5)` / `(-3661)` | `-0:00:05` / `-1:01:01` | L79-L82 |
| CB-135 | Row for locked limit | first column `L`, else empty | L302 |
| CB-136 | Row layout | `[lock, name, title, FormatSeconds(remaining), currentSlot, nextSlot, FormatSeconds(total)]` | L301-L309 |
| CB-137 | Table with 25 rows | shows 20 visible rows; with 3 rows shows 3 | L379 |
| CB-138 | TimeLow GUI | title `Wasted Youth Tracker 0.1.1 - Time Low`, message `Time is low for:`, AlwaysOnTop, at X42 Y42, no activate | L360-L361 |
| CB-139 | TimeUp GUI | title `... - Time Up`, message `Time is up for:`, AlwaysOnTop, x-centered Y42, no activate | L372-L373 |
| CB-140 | Status GUI | title `... - Status`, no message, not AlwaysOnTop | L349-L350 |
| CB-141 | Sound TimeLow | one beep 523 Hz, 500 ms | L401-L403 |
| CB-142 | Sound TimeUp | three beeps 1000 Hz, 500 ms | L391-L395 |
| CB-143 | Sound Error | one beep 2000 Hz, 1000 ms | L397-L399 |
| CB-144 | Status rows | limits sorted by name; limits with active titles first (one row per title), limits without titles last with empty title | L330-L347 |
| CB-145 | Two limits with same name | AHK drops one; Rust keeps both **[quirk]** | L331-L333 |
| CB-146 | `OK` button or `Escape` | destroys that GUI (Status, TimeLow, TimeUp, Error, Debug) | L616-L639 |
| CB-147 | Error GUI | AlwaysOnTop, read-only text 700 wide, OK focused | L564-L568 |
| CB-148 | `Ctrl+F12` | placeholder `Requesting status, please wait...` then status | L518-L523,L643-L645 |
| CB-149 | `Ctrl+Shift+F12` | debug dump with sections listed in 6.7 | L582-L611,L649-L651 |
| CB-150 | Debug dump window line | `title=<t> ids=<a/b> name=<proc>` | L589 |
| CB-151 | Debug dump footer | `Last successful request: <h:mm:ss> ago, duration <ms>ms`, `Log file:`, `Last error:` | L606-L609 |
| CB-152 | Tray icon | hidden unless `disable_enforcement` | L73-L74 |

### 8.7 ShutdownTime (section 7)

| ID | Input | Expected | AHK |
|---|---|---|---|
| CB-160 | Registry bytes `00 80 3E D5 DE B1 9D 01` (FILETIME 116444736000000000) | `0` (Unix epoch) | SD:7-12 |
| CB-161 | FILETIME 116444736000000000 + 10_000_000 * 86400 | `86400` | SD:11-12 |
| CB-162 | Value read little-endian from 8 bytes | `int64` LE | SD:7-11 |
| CB-163 | Registry value missing | AHK returns garbage (`-11644473600`); Rust: `None` **[quirk]** | SD:6,11 |
| CB-164 | Server comparison of last shutdown vs last activity (#52) | not implemented in AHK; behavior to be defined (not a parity test) | SD:2-4 |
| CB-165 | Sub-second FILETIME | integer division truncates toward zero | SD:11 |

### 8.8 Offline queue and cached enforcement (P3-10, Rust only; refines section 5)

The AHK client had no cache: after the offline grace period it doomed everything (CB-102) and never reported
what happened meanwhile. The Rust client keeps the activity and the last answers. A client without the offline
feature configured behaves exactly as section 8.5. The last column names the AHK line the case changes (T8 is the
"design gap" note in section 9).

| ID | Input | Expected | AHK |
|---|---|---|---|
| CB-200 | `/v1/config` answers with the mapping state of the account | remembered per SID (`mapped`/`unassigned`/`untracked`); a state that is not `mapped` stays fresh while the server repeats it | T8 |
| CB-201 | `/v1/rx` answers | limits (with remaining and total seconds) and, per sampled title, the limit ids are cached; titles accumulate across answers (bounded: 500 titles, 16 accounts) | T8 |
| CB-202 | Offline, a window of a cached limit stays open | the limit's remaining time is the cached value minus the seconds in which a counting window was sampled (each step at most 120 s); at 0 the window is doomed **with its title** (kill-time title check applies, unlike CB-102) and the time-up dialog is announced | L426-L433 |
| CB-203 | Offline, account cached as `unassigned`/`untracked` | nothing to enforce, nothing queued (the server would record nothing) | T8 |
| CB-204 | Offline, a sampled title the cache has never seen | cannot be classified: follows CB-100..CB-107 (doomed with title `""` only after 2 failures and more than `offline_grace_period_seconds`) | L426-L433 |
| CB-205 | Offline for any length (up to CB-206), cached limit has time left | nothing is doomed or closed (CB-102 does not fire for classified windows) | L426 |
| CB-206 | No cached answer for the SID, or the entry is older than 4 hours | plain CB-102 rule for all windows | L426 |
| CB-207 | A request succeeds again | offline usage resets to the server's numbers; offline dooms are cancelled (CB-109) | L443-L446 |
| CB-210 | A sample cannot be sent (any failed `/v1/rx`) | appended to the local queue with its client timestamp; bounded by 5760 samples and about 4 MiB, the oldest dropped first; always keeps the newest | T8 |
| CB-211 | Queued sample older than `RX_BATCH_MAX_AGE_SECONDS` minus 1 hour (about 71 h) | dropped before sending (the server would refuse the whole batch) | T8 |
| CB-212 | Next sample while the queue is not empty | the queue is flushed first, oldest first, in batches of at most 500 samples of one account, each with one idempotency key; the key and the sample range are reused unchanged until the server answers 200 (new nonce and signature each time); only after the queue is empty is the live sample sent | T8 |
| CB-213 | Service restarts between sending a batch and its acknowledgement | queue and key are on disk (the key is saved before the request), so the retry carries the same key and the server answers `duplicate` instead of recording twice | T8 |
| CB-214 | Queue holds samples of two accounts, or more than 500 | a batch never mixes accounts and holds at most 500 samples; with several accounts see CB-314 | T8 |
| CB-215 | Queue file unreadable/corrupt, or the disk is full | logged; an empty queue is used, or the queue stays in memory; enforcement never stops | T8 |
| CB-216 | A batch answered `400`/`413` (`clock_skew`, `sample_too_old`, `invalid_request`) | dropped with a log line, `last_error` reports it, the queue goes on (the batch can never succeed); any other failure (network, 5xx, 401, 429) keeps the batch for the next attempt | T8 |

### 8.9 Several Windows accounts at once (P3-15, Rust only; deliberate deviation from AHK)

The AHK client knew exactly one user (the one running the script, `A_UserName`). The Rust client runs as a
service and tracks **every interactive Windows account that is logged on**: the console user, users parked by fast
user switching, and RDP users. Nothing below exists in the AHK client, so the last column says `T9` (the
"design gap" note in section 9); everything else in sections 8.1-8.8 holds **per account**.

The design in one paragraph: an account is tracked from its logon until its logoff. Each tracked account has its
own settings, its own enforcement state (doom timers, warnings, offline measurement) and its own cached limits, and
sends its own signed `/v1/rx` every sample interval. The SID is the one Windows reports for the pipe client of the
account's helper (P3-8), never anything a helper says. The windows an account is judged on are the windows that run
in its own Terminal-services sessions, so two children on one PC can never consume or hold each other's limits.

| ID | Input | Expected | AHK |
|---|---|---|---|
| CB-300 | Account is `unassigned` and `/v1/config` carries `account.default_limit` | The client enforces that daily allowance itself (the server records nothing for the account): a synthetic limit "Default allowance" (id 0, never a server id) with `daily_seconds` per **local day**, used up by every sample interval in which the account has at least one window (at most 120 s per step, so a standby does not drain it). All of the account's windows count against it. Time-up, warning, grace and kill follow CB-040..097 like any limit. The usage is kept per SID in the limit cache, so restarting the service does not hand out a fresh allowance | T9 |
| CB-301 | Local midnight passes | The allowance of that account starts over. The day boundary uses the local time zone of the PC (daylight saving included); two accounts never share an allowance | T9 |
| CB-302 | `default_limit.daily_seconds` is 0 | No time at all: the account's windows are doomed with the first sample | T9 |
| CB-303 | Offline, account `unassigned` | The allowance keeps being enforced locally with the last amount the server sent (it needs no server). Samples are not queued (CB-203). After a restart while offline the amount is unknown until the first successful `/v1/config`: nothing is enforced for that account then | T9 |
| CB-304 | Account is `untracked` | Reported once after the service starts (the first `/v1/rx` creates or refreshes the account row and its display name), then not sampled and not sent again; never doomed, warned or closed. The mapping state is re-read with the config refresh | T9 |
| CB-305 | The parent assigns, untracks or unassigns an account in the web interface | Takes effect within `CONFIG_REFRESH_SECONDS` (300 s), or at once when a `/v1/rx` answer already carries the new status: the settings (a child may have overrides) and the allowance are fetched again and the next sample is judged by the new state | T9 |
| CB-310 | Two or more accounts are logged on | One state per SID: separate settings (`/v1/config?sid=` per account), enforcer, doom timers, warning state, `last_error` and cache entry. A limit of one account never affects the other, even for the same application. The next sample is due after the shortest `sample_interval_seconds` of the tracked accounts | T9 |
| CB-311 | A dialog, a window to close or a watched process | The windows and watched processes of an account are those of its own sessions only. Time-low, time-up, offline notice, status and `CloseWindow` go to the helper of that account's SID and to no other helper. When the account has no helper the close falls back to the service (CB-087) | T9 |
| CB-312 | An account's session is `Disconnected` (fast user switching, closed RDP window) | Its programs keep running, so it keeps being tracked while it has windows. Once a disconnected account has been reported at least once and has no windows, no `/v1/rx` is sent for it until a window appears or the session reconnects | T9 |
| CB-313 | Logon, logoff | A new account is picked up within a second of its helper connecting: its config is fetched at once and its first `/v1/rx` follows with the next sample round (at most one interval later). At logoff the account's state is dropped at once (no more requests, its doom timers die with its windows); its cached limits stay for the next logon. The same SID in two sessions (console and RDP) is **one** account with both sessions' windows | T9 |
| CB-314 | Offline queue holds samples of several accounts | Samples are queued per account (CB-203 applies per account) and sent as one batch per account (a batch names one account, `docs/api/v1.md` 4.3), the account of the oldest queued sample first; its samples need not be adjacent in the queue. A batch in flight keeps its key and sample set (CB-213) | T9 |
| CB-315 | One account's `/v1/rx` fails with a network error | The remaining accounts of this round are not tried (each would only wait out the same timeout): they are treated as failed and enqueued like the first (CB-210), and every account is then enforced from its own cache (CB-202..206) or falls back to CB-102 | T9 |

Decisions made here, in case they are questioned later:

* **Unassigned means a short leash, not no tracking.** The parent prompt on the dashboard ("Unassigned accounts")
  is how the account gets a child; until then the server's `unassigned_daily_minutes` (30 by default) applies,
  enforced by the client because the server records nothing.
* **Untracked is reported once**, not never: the server needs one `/v1/rx` to learn the account's display name.
  After that every sample would only add traffic.
* **Disconnected sessions are followed only while they have windows**, because a user who is not at a display
  cannot be spending time, but a game or video left running can.
* **No limit is shared between accounts** even if a human uses two accounts: the parent maps both accounts to the
  same child in the web interface when that is wanted, and the server then counts both (one child, one limit).
* The single-account `--console` mode and the Linux development stand-ins are the same code with one account.

## 9. AHK TODOs: resolve, don't copy

Every TODO or known weakness in the AHK source. None is parity: the Rust client resolves each one deliberately.

| # | AHK location | TODO / weakness | Resolution direction |
|---|---|---|---|
| T1 | L50 | "Consider moving these defaults [ignore_processes] to the server." | Server-owned default ignore list; client keeps only a minimal built-in safety list |
| T2 | L67 | "Is this a loophole?" (`DetectHiddenWindows, Off`) | Enumerate hidden but real top-level windows too; decide explicitly (P3-5) |
| T3 | L118-L119 | Real PID of window vs shared host (UWP/Application Frame Host); send process name to server | Resolve true owner process; deny-list protected processes |
| T4 | L279 | `300` low-time threshold -> config option | Configurable `time_low_seconds`, default 300 |
| T5 | L407 | HTTP caching on `MSXML2.XMLHTTP` for config retrieval | Explicit no-cache; no stale config |
| T6 | L569 | "Should we use (possibly disabled) system sounds instead? Or bundle mp3-s?" | **Resolved (P3-9.4):** plain `Beep` tones at the AHK frequencies (CB-141..143), no system sounds and no bundled audio: parity, no files in the MSI, independent of the child's sound scheme. Played on a worker thread so the pipe loop never blocks |
| T7 | SD:2-4 (#52) | Send last shutdown time to server; alert if latest activity log is older than a few minutes | Define threshold and wire field in the v1 protocol |
| T8 | L18-L20,L101 | Offline = dooming everything; no cache (not a TODO but a design gap) | Cached enforcement while offline (P3-10.3, CB-200..CB-207) |
| T9 | L1-L20 | One user only: the script tracks the account it runs as; a second logged-on account is not seen (not a TODO but a design gap) | Every logged-on account tracked at once, one state each, unassigned accounts under the server default allowance (P3-15, CB-300..CB-315) |

Additional undocumented weaknesses listed above (not TODOs in source but covered by `[quirk]` cases): duplicate
root ids (CB-026), newline in titles (CB-037), parse of blank title lines (CB-064), shared-PID kill (CB-096),
offline dooms not cancelled on reconnect (CB-109), log deletion at 1 MiB (CB-115), same-named limits in status
(CB-145), missing registry value (CB-163), unvalidated config types (section 1.1), no HTTP timeout (section 2.3),
missing INI keys (section 1).

## 10. Coverage check

Every `CB-nnn` row above carries at least one AHK line reference (L-number in the AHK file or `SD:` for the
snippet) in its last column. CB-nnn ids are stable: later tasks (P3-4.x core tests, P3-14 parity sign-off) cite
them. New ids are only appended; do not renumber. The ids start with `CB-001` and some numbers are skipped
between groups on purpose (CB-020, CB-040, CB-080, CB-100, CB-130, CB-160, CB-200, CB-300) so groups can grow.
