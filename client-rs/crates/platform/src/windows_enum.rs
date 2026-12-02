//! P3-5.1: enumerate top-level windows (`GetAllWindows`, spec section 2.1).
//!
//! The trait yields core's [`RawWindow`]: `id` and `title` are those of the root **owner**
//! window (CB-024, so "Open File" dialogs collapse into their application) while `process` is
//! the image name of the *original* window's process (CB-027). Grouping, de-duplication and the
//! ignore list stay in core (`ProcessFilter::build_sample`).
//!
//! ## Hidden-window decision (spec T2, "Is this a loophole?")
//!
//! AHK ran with `DetectHiddenWindows, Off`. A window with `WS_VISIBLE` cleared cannot be seen or
//! used, so it cannot be what a child is wasting time on; the genuine ways to hide an in-use
//! window (minimise, other virtual desktop, cloaked UWP window) all keep `WS_VISIBLE` and are
//! therefore enumerated. A child who truly hides a window is caught instead by *watched
//! processes* (P3-5.4), which need no window at all. Enumerating every hidden window would
//! report IME, tooltip and helper windows ("Default IME", "MSCTFIME UI") to the server and could
//! doom them, so the default is [`HiddenPolicy::VisibleOnly`]. [`HiddenPolicy::RealHidden`]
//! implements the stricter reading (hidden but unowned, non-tool, titled windows) and can be
//! switched on if real-PC testing shows a gap; see `MANUAL-CHECKS.md` row WE-4.

use wyt_core::RawWindow;

use crate::error::Result;

#[derive(Debug, Clone, Copy, PartialEq, Eq, Default)]
pub enum HiddenPolicy {
    /// Only windows with `WS_VISIBLE` (parity with AHK, CB-023). Default.
    #[default]
    VisibleOnly,
    /// Also hidden windows that look like real application windows.
    RealHidden,
}

/// The facts about a window the include decision needs.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct WindowFlags {
    pub visible: bool,
    /// The window has an owner window (dialogs, IME, tooltips).
    pub owned: bool,
    /// `WS_EX_TOOLWINDOW`: floating tool palettes and helper windows.
    pub tool_window: bool,
    pub has_title: bool,
}

/// Pure include decision for one enumerated window (before root-owner resolution).
pub fn should_enumerate(flags: WindowFlags, policy: HiddenPolicy) -> bool {
    if flags.visible {
        return true;
    }
    match policy {
        HiddenPolicy::VisibleOnly => false,
        HiddenPolicy::RealHidden => flags.has_title && !flags.owned && !flags.tool_window,
    }
}

pub trait WindowEnumerator {
    /// Snapshot of all top-level windows that pass the hidden-window policy. Titles may be
    /// empty; core drops those (CB-021).
    fn windows(&self) -> Result<Vec<RawWindow>>;

    /// Like [`Self::windows`], but only those that belong to one of the terminal-services
    /// `sessions` (the session of the owning process); an empty list means all. Used to give
    /// each Windows account only its own windows when several are logged on (CB-310). Adapters
    /// that know no sessions return everything.
    fn windows_in_sessions(&self, sessions: &[u32]) -> Result<Vec<RawWindow>> {
        let _ = sessions;
        self.windows()
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn flags(visible: bool, owned: bool, tool: bool, title: bool) -> WindowFlags {
        WindowFlags {
            visible,
            owned,
            tool_window: tool,
            has_title: title,
        }
    }

    #[test]
    fn cb023_hidden_windows_excluded_by_default() {
        assert!(!should_enumerate(
            flags(false, false, false, true),
            HiddenPolicy::VisibleOnly
        ));
    }

    #[test]
    fn visible_windows_always_included() {
        for p in [HiddenPolicy::VisibleOnly, HiddenPolicy::RealHidden] {
            assert!(should_enumerate(flags(true, true, true, false), p));
        }
    }

    #[test]
    fn real_hidden_includes_titled_unowned_non_tool_windows_only() {
        let p = HiddenPolicy::RealHidden;
        assert!(should_enumerate(flags(false, false, false, true), p));
        assert!(!should_enumerate(flags(false, true, false, true), p));
        assert!(!should_enumerate(flags(false, false, true, true), p));
        assert!(!should_enumerate(flags(false, false, false, false), p));
    }
}
