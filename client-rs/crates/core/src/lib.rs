//! Platform-independent client logic. Nothing in this crate talks to the operating system,
//! so it can be tested exhaustively with a fake clock and fake window lists.

pub mod access;
pub mod action;
pub mod clock;
pub mod config;
pub mod doom;
pub mod enforcer;
pub mod filter;
pub mod limit_cache;
pub mod offline;
pub mod protocol;
pub mod signing;
pub mod warn;

pub use access::{Access, Verdict};
pub use action::{Action, LimitTitle, SessionEnd};
pub use clock::{Clock, FakeClock, SystemClock};
pub use doom::{DoomSettings, DoomTracker, WindowLookup};
pub use enforcer::{Enforcer, LimitStatus, Policy};
pub use filter::{Config, ProcessFilter, RawWindow, Window, DEFAULT_IGNORE_PROCESSES};
pub use limit_cache::{CachedLimit, Evaluation, LimitCache, DEFAULT_LIMIT_ID, DEFAULT_LIMIT_NAME};
pub use offline::OfflineTracker;
pub use warn::{WarnTracker, DEFAULT_WARN_SECONDS};
