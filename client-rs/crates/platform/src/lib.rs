//! Windows adapters for the client service, kept thin and behind traits so `wyt-core` stays
//! testable. The real implementations live in [`win`] and exist only under `cfg(windows)`; on
//! other targets the crate still compiles (traits, pure logic, fakes) so Linux checks keep
//! working. Behaviour of the real API calls is verified with `MANUAL-CHECKS.md`.

pub mod control;
pub mod error;
pub mod fakes;
pub mod hostname;
pub mod input;
pub mod watch;
pub mod windows_enum;

#[cfg(windows)]
pub mod win;
#[cfg(windows)]
pub mod win_token;

pub use control::{guard, is_protected_process, CloseOutcome, ProcessKiller, WindowCloser};
pub use error::{ErrorKind, PlatformError, Result};
pub use fakes::FakeDesktop;
pub use hostname::{
    host_from_title, host_from_url_text, hostname_for, is_browser_process, path_from_url_text,
    strip_browser_suffix, AddressBarSource, NoAddressBar,
};
pub use input::{idle_from_ticks, ForegroundSource, ForegroundWindow, IdleSource};
pub use watch::{first_pid_by_name, sample_with_watch, ProcessInfo, ProcessLister};
pub use windows_enum::{should_enumerate, HiddenPolicy, WindowEnumerator, WindowFlags};
