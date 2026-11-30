//! P3-5.3: ending windows and processes (`TerminateWindow` / `TerminateProcess`, spec section 4).
//!
//! Timing (grace period, `kill_after_seconds`, waiting for the window to go away) belongs to core;
//! these adapters perform exactly one step each and report what happened.

use crate::error::Result;

/// What a [`WindowCloser::close`] call did.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum CloseOutcome {
    /// `WM_CLOSE` was posted. The window may still refuse (e.g. a "save?" prompt); core checks
    /// again after `kill_after_seconds` (CB-086, CB-087).
    Posted,
    /// The title no longer matches the doomed title: the user moved on (CB-088, CB-090).
    TitleChanged,
    /// The window no longer exists (CB-089).
    Gone,
}

pub trait WindowCloser {
    /// Post a graceful close to window `id`, but only if its *current* title equals
    /// `expected_title` (case-sensitive, CB-090). An empty `expected_title` skips the check
    /// (offline dooming, CB-091). The guard is evaluated here as well as in core so the window
    /// cannot change between core's check and the post.
    fn close(&self, id: u64, expected_title: &str) -> Result<CloseOutcome>;
}

pub trait ProcessKiller {
    /// Terminate a process by PID (watched processes, CB-095). Refuses protected processes with
    /// [`ErrorKind::Protected`](crate::ErrorKind::Protected).
    fn kill_pid(&self, pid: u32) -> Result<()>;

    /// Terminate the process that really owns window `id` (CB-087). Resolves UWP frame-host
    /// windows to the hosted app and refuses protected processes (CB-096, spec T3).
    fn kill_window_owner(&self, id: u64) -> Result<()>;
}

/// The title-match guard shared by the real adapter and the fake: decides what to do given the
/// doomed title and the window's current title (`None` = window gone).
pub fn guard(expected_title: &str, current_title: Option<&str>) -> Option<CloseOutcome> {
    match current_title {
        None => Some(CloseOutcome::Gone),
        Some(_) if expected_title.is_empty() => None,
        Some(current) if current == expected_title => None,
        Some(_) => Some(CloseOutcome::TitleChanged),
    }
}

/// Processes that are never terminated, whatever the server says (spec T3, CB-096).
/// Case-insensitive on the image base name.
const PROTECTED: [&str; 24] = [
    "system",
    "registry",
    "smss.exe",
    "csrss.exe",
    "wininit.exe",
    "winlogon.exe",
    "services.exe",
    "lsass.exe",
    "lsaiso.exe",
    "svchost.exe",
    "dwm.exe",
    "fontdrvhost.exe",
    "explorer.exe",
    "sihost.exe",
    "taskhostw.exe",
    "runtimebroker.exe",
    "shellexperiencehost.exe",
    "startmenuexperiencehost.exe",
    "searchhost.exe",
    "ctfmon.exe",
    "audiodg.exe",
    "applicationframehost.exe",
    "wyt-service.exe",
    "wyt-helper.exe",
];

pub fn is_protected_process(image_name: &str) -> bool {
    let n = image_name.to_lowercase();
    PROTECTED.contains(&n.as_str())
}

/// The shared UWP frame host whose windows must be resolved to the hosted app first.
pub fn is_frame_host(image_name: &str) -> bool {
    image_name.eq_ignore_ascii_case("ApplicationFrameHost.exe")
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn guard_passes_on_exact_title() {
        assert_eq!(guard("Tab A", Some("Tab A")), None);
    }

    #[test]
    fn cb088_guard_blocks_changed_title() {
        assert_eq!(
            guard("Tab A", Some("Tab B")),
            Some(CloseOutcome::TitleChanged)
        );
    }

    #[test]
    fn cb089_guard_reports_gone() {
        assert_eq!(guard("Tab A", None), Some(CloseOutcome::Gone));
        assert_eq!(guard("", None), Some(CloseOutcome::Gone));
    }

    #[test]
    fn cb090_guard_is_case_sensitive() {
        assert_eq!(
            guard("Tab A", Some("tab a")),
            Some(CloseOutcome::TitleChanged)
        );
    }

    #[test]
    fn cb091_empty_expected_title_skips_check() {
        assert_eq!(guard("", Some("anything")), None);
    }

    #[test]
    fn cb096_protected_processes() {
        for n in [
            "csrss.exe",
            "SVCHOST.EXE",
            "ApplicationFrameHost.exe",
            "System",
        ] {
            assert!(is_protected_process(n), "{n}");
        }
        assert!(!is_protected_process("notepad.exe"));
        assert!(!is_protected_process(""));
    }

    #[test]
    fn frame_host_detection() {
        assert!(is_frame_host("applicationframehost.exe"));
        assert!(!is_frame_host("notepad.exe"));
    }
}
