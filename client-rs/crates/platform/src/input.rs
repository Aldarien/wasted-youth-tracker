//! P3-5.2: foreground window and user idle time, as small separate traits.

use std::time::Duration;

use crate::error::Result;

/// The window the user is currently looking at.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct ForegroundWindow {
    /// Root owner window id, same id space as `RawWindow::id`.
    pub id: u64,
    pub title: String,
    pub pid: u32,
    /// Image name of the owning process; empty if it could not be opened.
    pub process: String,
}

pub trait ForegroundSource {
    /// `None` when no window has focus (lock screen, desktop switch, secure desktop).
    fn foreground(&self) -> Result<Option<ForegroundWindow>>;
}

pub trait IdleSource {
    /// Time since the last keyboard or mouse input of the interactive session.
    fn idle_for(&self) -> Result<Duration>;
}

/// Idle time from `GetLastInputInfo`'s 32-bit tick and `GetTickCount`. Both wrap every
/// ~49.7 days, so a wrapping subtraction is the correct difference.
pub fn idle_from_ticks(now_tick: u32, last_input_tick: u32) -> Duration {
    Duration::from_millis(u64::from(now_tick.wrapping_sub(last_input_tick)))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn plain_difference() {
        assert_eq!(idle_from_ticks(5_000, 2_000), Duration::from_secs(3));
    }

    #[test]
    fn no_idle() {
        assert_eq!(idle_from_ticks(10, 10), Duration::ZERO);
    }

    #[test]
    fn tick_counter_wrap_is_handled() {
        // last input 1 s before the counter wrapped, now 2 s after.
        assert_eq!(
            idle_from_ticks(2_000, u32::MAX - 999),
            Duration::from_millis(3_000)
        );
    }
}
