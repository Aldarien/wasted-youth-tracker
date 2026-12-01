# wyt-platform

Windows adapters for the client service, behind traits so `wyt-core` stays testable. The real
implementations are in `win.rs` (`windows` crate, `cfg(windows)` only). On other targets the
crate still compiles: traits, pure logic and in-memory fakes are always available.

| Trait | Windows adapter | Fake | Spec |
|---|---|---|---|
| `WindowEnumerator` (yields core `RawWindow`) | `Win32Windows` (`EnumWindows`) | `FakeDesktop` | section 2.1, T2 |
| `wyt_core::WindowLookup` (reused from core) | `Win32Windows` | `FakeDesktop` | section 4.2 |
| `ForegroundSource`, `IdleSource` | `Win32Input` | `FakeDesktop` | `GetLastInputInfo` |
| `WindowCloser`, `ProcessKiller` | `Win32Control` | `FakeDesktop` | section 4, T3 |
| `ProcessLister` + `sample_with_watch` | `Win32Processes` (ToolHelp) | `FakeDesktop` | section 2.2 |
| `AddressBarSource` + `hostname_for` | none yet | `NoAddressBar` | v1 `hostname` |

No traits were added to `wyt-core`; everything reuses `RawWindow`, `Window`, `ProcessFilter` and
`WindowLookup`.

## Decisions

* **Hidden windows (T2).** Only `WS_VISIBLE` windows are enumerated (`HiddenPolicy::VisibleOnly`).
  Minimised, cloaked and other-virtual-desktop windows keep `WS_VISIBLE` and are included. A
  stricter `RealHidden` policy exists (hidden, titled, unowned, not a tool window) but is off:
  it would report IME/helper windows. Hiding a window to evade a limit is covered by watched
  processes, which need no window.
* **Process-name matching.** Exact, case-insensitive match on the image *base name* from the
  process snapshot; first process in snapshot order wins.
* **Killing (T3).** Process termination uses one handle for name check and termination (no
  PID-reuse race), refuses a deny list of system/shell processes and the service itself, and
  resolves `ApplicationFrameHost.exe` windows to the hosted app's PID. `WM_CLOSE` re-checks the
  title guard (case-sensitive, empty = skip) at post time.

## Browser hostname extraction (P3-5.5)

Method: (1) address-bar text through `AddressBarSource` when available (exact); (2) otherwise the
window title heuristic in `host_from_title`: strip the browser suffix, then accept only a page
title that is itself a URL (`example.com/path`, shown by browsers for untitled pages) or a token
with an explicit `http(s)://` scheme. Only known browser images are considered.

### Limits

* **The host of a normally titled page is NOT in the title.** `YouTube - Mozilla Firefox` yields
  `None`. Title-only mode therefore reports a host for few windows.
* No UI Automation reader exists yet, so `AddressBarSource` has no Windows implementation; the
  address bar would also be unreadable for fullscreen/kiosk windows and some privacy settings.
* Only the active tab's title is visible; background tabs are never seen.
* A bare dotted word (`Node.js`) is deliberately not treated as a host.
* The Edge suffix variants (profile name, `and N more pages`) are only partly handled.
* `www.` is kept (server example uses `www.youtube.com`); punycode/IDN hosts are not decoded.
