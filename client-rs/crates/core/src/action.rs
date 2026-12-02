//! What the enforcement core asks the outside world to do. The core never touches windows or
//! processes itself; the service and its adapters execute these actions.

/// One row of the time-low / time-up tables: a limit and a window title it applies to.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct LimitTitle {
    pub limit_id: u32,
    pub title: String,
}

/// What happens to the child's session or the PC at the end of the time (`enforcement` in
/// `GET /v1/config`). Anything the server sends that is not known is `None`: a typo never logs
/// anybody off.
#[derive(Debug, Clone, Copy, Default, PartialEq, Eq)]
pub enum SessionEnd {
    #[default]
    None,
    /// Lock the screen (the child signs in again).
    Lock,
    /// Sign the account out.
    Logoff,
    /// Shut the PC down (only when no other account is signed in).
    Shutdown,
}

impl SessionEnd {
    pub fn from_server(text: &str) -> Self {
        match text.trim().to_ascii_lowercase().as_str() {
            "lock" => Self::Lock,
            "logoff" => Self::Logoff,
            "shutdown" => Self::Shutdown,
            _ => Self::None,
        }
    }

    /// Plain words for the message shown to the child ("... will be <this> in 30 seconds").
    pub fn describe(self) -> &'static str {
        match self {
            Self::None => "left alone",
            Self::Lock => "locked",
            Self::Logoff => "signed out",
            Self::Shutdown => "shut down",
        }
    }
}

impl<'de> serde::Deserialize<'de> for SessionEnd {
    fn deserialize<D: serde::Deserializer<'de>>(d: D) -> Result<Self, D::Error> {
        let text = String::deserialize(d).unwrap_or_default();
        Ok(Self::from_server(&text))
    }
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub enum Action {
    /// Windows of a blocked site or program were found and will be closed in a moment: show the
    /// "blocked" message once per title. Carries the window titles.
    Blocked(Vec<String>),
    /// The session or PC will be ended in `seconds` (warn the child), see [`SessionEnd`].
    EndingSoon { kind: SessionEnd, seconds: i64 },
    /// Do it now: lock, sign out or shut down.
    EndSession(SessionEnd),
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
