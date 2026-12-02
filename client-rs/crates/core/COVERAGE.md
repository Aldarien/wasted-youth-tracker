# wyt-core: `CB-nnn` coverage (P3-4)

Spec: `docs/client-behavior.md` section 8. "Tested" means a unit test in this crate names the
case (`cbNNN_...`) or cites it in its name. Everything else is **deferred** to the crate that owns
it, because it needs I/O, GUI, the wire protocol or logging, none of which belong in the pure core.

| Module | Subtask | Cases tested |
|---|---|---|
| `doom` | P3-4.1, P3-4.2 | CB-080..091, 094, 095, 097 |
| `warn` | P3-4.3 | CB-042..045, 050..054 |
| `filter` | P3-4.4 | CB-001..010, 014, 019, 020..022, 025..027, 029..031, 033, 034, 037 |
| `offline` | P3-4.5, P3-6.5 | CB-018, 066 (counters), 100..105, 108; `resume()` |
| `enforcer` | P3-4.6 + glue | CB-040, 045..054, 065, 069, 085, 092, 093, 102, 105..109 |

## Decisions

- **`disable_enforcement` (CB-014, 092, 093):** `Close`/`Kill`/`KillProcess` are never emitted.
  Timers still run and the would-be action comes out as `Action::Skipped(msg)` (the AHK debug
  window text), so the helper can show it. Time-up/low notifications (`Warn`, `AskClose`) are
  still emitted, as in AHK.
- **Kill step:** AHK waited inside `WinClose`. The core emits `Close` at `grace`, and `Kill` at
  `grace + kill_after` only if the adapter's `WindowLookup` still reports the window (CB-086/087).
- **CB-109 (resolved, not copied):** `on_sample` cancels offline dooms that have not yet reached
  the close step. Limit-based dooms are kept.
- **CB-026, 037 (resolved):** ids de-duplicated; newlines in titles replaced by a space.
- **CB-002:** `AutoHotkey.exe` and `Wasted Youth Tracker.exe` replaced by `wyt-service.exe` and
  `wyt-helper.exe`. Ignore values are trimmed (AHK did not).
- **T4:** `warn_seconds` is configurable, default 300.
- Numeric options are validated; an invalid value keeps the default and yields an error message.
- Watch keys require a non-empty name and title (`a.exe=` is invalid, as in AHK's `=[^=]+$`).

## Deferred (not in this crate)

| Cases | Owner |
|---|---|
| CB-011..013, 015..017 (config/log fetch, startup order, loop cadence) | service (P3-6) |
| CB-023, 024, 028, 032 (hidden windows, root-owner resolution, first PID) | Windows adapters (P3-5) |
| CB-035, 036, 038, 040 (parse), 041, 059..064, 066 (LAST_ERROR), 067, 068 | protocol (P3-3) / service |
| CB-043 (clearing flag) | tested in `warn`; GUI parts below |
| CB-055..058, 070, 130..152 (GUIs, sounds, status table, `FormatSeconds`) | helper UI (P3-9) |
| CB-096 (never kill shared/protected processes) | adapters (P3-5.3) |
| CB-110..123 (logging, last error, log rotation) | service logging |
| CB-160..165 (`ShutdownTime`) | service (P3-9/P3-10), needs registry access |
- **Standby/resume (P3-6.5):** `Enforcer::on_resume` restarts the offline measurement from "now"
  and clears the failure count. CB-100 alone only tolerates one failure; after a long standby
  the second failure (15 s later, network still coming up) would otherwise doom everything
  because the last success is hours old. The service calls it on a power-resume event or when
  the wall clock jumps.
