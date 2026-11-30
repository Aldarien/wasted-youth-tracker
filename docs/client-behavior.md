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
8. Not enforced offline: limits are not cached (resolve with P3-10.3: enforce from cache while offline).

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
- Otherwise build `TimeLow` (title "Time Low", message `Time is low for:`, `AlwaysOnTop`), show at `X42 Y42`
  without activating, play `SoundTimeLow` (L360-L362).

### 6.4 TimeUp (`ShowOrDestroyTimeUpGui`, L365-L375)

- `timeUp` empty => destroy the GUI (L366-L369).
- `timeUp` non-empty but `newlyDoomed == false` => leave as is (L370-L371).
- Otherwise build `TimeUp` (title "Time Up", message `Time is up for:`, `AlwaysOnTop`), show at `xCenter Y42` without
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
