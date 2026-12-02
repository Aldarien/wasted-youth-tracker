//! Error type shared by every adapter trait.

use std::fmt;

/// Why an adapter call failed. Adapters report; the service decides what to do (log, retry).
#[derive(Debug, Clone, PartialEq, Eq)]
pub enum ErrorKind {
    /// The window or process no longer exists.
    NotFound,
    /// The OS refused (insufficient rights, protected process).
    AccessDenied,
    /// We refused on purpose: system or critical process, or the service itself.
    Protected,
    /// Any other OS failure; carries the raw code (Win32 error or HRESULT).
    Os(u32),
    /// The adapter is not available on this platform (non-Windows builds).
    Unsupported,
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct PlatformError {
    pub kind: ErrorKind,
    pub context: String,
}

impl PlatformError {
    pub fn new(kind: ErrorKind, context: impl Into<String>) -> Self {
        Self {
            kind,
            context: context.into(),
        }
    }

    pub fn unsupported(context: impl Into<String>) -> Self {
        Self::new(ErrorKind::Unsupported, context)
    }
}

impl fmt::Display for PlatformError {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "{}: {:?}", self.context, self.kind)
    }
}

impl std::error::Error for PlatformError {}

pub type Result<T> = std::result::Result<T, PlatformError>;
