//! What the enforcement core asks the outside world to do. The core never touches windows or
//! processes itself; the service and its adapters execute these actions.

/// One row of the time-low / time-up tables: a limit and a window title it applies to.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct LimitTitle {
    pub limit_id: u32,
    pub title: String,
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub enum Action {
    /// Time is low (CB-051): show the "time low" dialog once per limit.
    Warn(Vec<LimitTitle>),
    /// Windows were newly doomed (CB-057): show the "time up" dialog listing every row.
    AskClose(Vec<LimitTitle>),
    /// The server is unreachable and windows were doomed (CB-102).
    OfflineNotice,
    /// Ask a window to close gracefully (WM_CLOSE); grace period is over (CB-086).
    Close { id: u64, title: String },
    /// The window survived the graceful close: kill its process (CB-087).
    Kill { id: u64 },
    /// Kill a watched, windowless process (CB-083, CB-095).
    KillProcess { pid: u32 },
    /// Enforcement is disabled: only report what would have happened (CB-092, CB-093).
    Skipped(String),
}
