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
