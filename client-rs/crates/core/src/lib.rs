//! Platform-independent client logic. Nothing in this crate talks to the operating system,
//! so it can be tested exhaustively with a fake clock and fake window lists.

pub mod clock;

pub use clock::{Clock, FakeClock, SystemClock};
