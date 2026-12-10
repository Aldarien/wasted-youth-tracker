//! Message types. Both directions are internally tagged JSON objects (`{"type": "..."}`).

use serde::{Deserialize, Serialize};

/// One row of the time-low / time-up dialogs: a limit and a window title it applies to.
#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct LimitRow {
    pub limit_id: u32,
    pub title: String,
}

/// One row of the status window (`docs/client-behavior.md` section 6.2/6.5). An empty `title`
/// is a limit without an active window.
#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct StatusRow {
    pub locked: bool,
    pub limit: String,
    pub title: String,
    pub remaining_seconds: i64,
    pub current_slot: String,
    pub next_slot: String,
    pub total_seconds: i64,
}

/// The account the helper believes it runs as. Never trusted by the service.
#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct AccountClaim {
    pub sid: String,
    pub name: String,
}

/// One top-level window as the helper sees it in its own session: `id` and `title` are those of the
/// root owner window, `process` the image name of the window's own process (same meaning as
/// `wyt_core::RawWindow`).
#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct WindowInfo {
    pub id: u64,
    pub title: String,
    pub process: String,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub path: Option<String>,
    /// Text of the address bar when the window is a browser and the helper could read it.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub url: Option<String>,
}

/// Service to helper.
#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
#[serde(tag = "type", rename_all = "snake_case")]
pub enum ServiceMessage {
    /// CB-051: "Time is low for:" with these rows.
    ShowWarning {
        rows: Vec<LimitRow>,
    },
    /// CB-057: "Time is up for:" with these rows; `message` replaces the default heading
    /// (offline dooming, CB-102).
    ShowTimeUp {
        rows: Vec<LimitRow>,
        message: Option<String>,
    },
    /// These windows are blocked here and will be closed: a notification (or, when that is not
    /// possible, a window) for the child.
    ShowBlocked {
        titles: Vec<String>,
    },
    ShowStatus {
        rows: Vec<StatusRow>,
    },
    /// The error window (CB-122).
    ShowError {
        text: String,
    },
    /// Whether `ShowError` windows are shown (P3-9.5): true while the config has
    /// `disable_enforcement` (CB-014). Sent after `Ack` when a helper connects and again on every
    /// change; a helper that never hears it shows no error windows.
    ShowErrors {
        enabled: bool,
    },
    /// Ask the window to close. `title` is the guard the service already checked; the helper may
    /// re-check it before posting `WM_CLOSE`.
    CloseWindow {
        hwnd: u64,
        title: String,
    },
    /// The window did not close: terminate the process that owns it. Done by the helper, because
    /// the service (session 0) cannot reach the windows of the child's session. `title` is the guard.
    KillWindow {
        hwnd: u64,
        title: String,
    },
    /// Enumerate the windows of the helper's own session. The helper answers with
    /// [`HelperMessage::Windows`] carrying the same `request`. (Protocol version 2.)
    ListWindows {
        request: u64,
    },
    /// Warn that the session will end soon (`message`); `can_ask` adds the button that asks the
    /// parent for more time.
    ShowEnding {
        message: String,
        can_ask: bool,
    },
    /// Lock the screen, sign the account out or shut the PC down (`kind` is `lock`, `logoff` or
    /// `shutdown`). Done by the helper because it runs with the child's own token.
    EndSession {
        kind: String,
    },
    /// The service accepted the helper's `Hello`.
    Ack,
    Error {
        message: String,
    },
}

/// Helper to service.
#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
#[serde(tag = "type", rename_all = "snake_case")]
pub enum HelperMessage {
    /// First message after connecting. `session` and `account` are claims (diagnostics only).
    Hello {
        pid: u32,
        session: u32,
        account: Option<AccountClaim>,
    },
    /// Answer to [`ServiceMessage::ListWindows`]. `truncated` is set when the list was cut to fit
    /// one frame (the rest is not reported).
    Windows {
        request: u64,
        windows: Vec<WindowInfo>,
        /// Root owner window that has the focus, if any.
        foreground: Option<u64>,
        truncated: bool,
    },
    /// The child pressed "ask for more time". Sent on a short-lived connection of its own (the
    /// main one is busy reading), which the service identifies from the pipe client token.
    RequestTime,
    /// The last message was executed.
    Ack,
    /// The last message could not be executed.
    Error { message: String },
}
