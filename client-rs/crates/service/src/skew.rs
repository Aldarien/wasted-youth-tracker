//! Clock skew correction (`docs/api/v1.md` section 3.3: clients with a drifting clock read
//! `server_time` and apply the offset). The signer owns a [`SkewClock`]; the API client holds the
//! matching [`SkewHandle`] and adjusts it when the server reports `timestamp_out_of_window`.

use std::sync::atomic::{AtomicI64, Ordering};
use std::sync::Arc;

use wyt_core::Clock;

/// Wraps a clock and adds the learned offset (seconds, server minus local).
#[derive(Debug, Clone)]
pub struct SkewClock<C: Clock> {
    inner: C,
    offset: Arc<AtomicI64>,
}

/// Write side of the offset.
#[derive(Debug, Clone)]
pub struct SkewHandle {
    offset: Arc<AtomicI64>,
}

impl<C: Clock> SkewClock<C> {
    pub fn new(inner: C) -> (Self, SkewHandle) {
        let offset = Arc::new(AtomicI64::new(0));
        (
            Self {
                inner,
                offset: Arc::clone(&offset),
            },
            SkewHandle { offset },
        )
    }
}

impl<C: Clock> Clock for SkewClock<C> {
    fn now(&self) -> i64 {
        self.inner.now() + self.offset.load(Ordering::SeqCst)
    }
}

impl SkewHandle {
    /// The server said it is `server_time` while we signed with `signed_timestamp`: shift
    /// future timestamps by the difference.
    pub fn correct(&self, signed_timestamp: i64, server_time: i64) {
        self.offset
            .fetch_add(server_time - signed_timestamp, Ordering::SeqCst);
    }

    pub fn offset(&self) -> i64 {
        self.offset.load(Ordering::SeqCst)
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use wyt_core::FakeClock;

    #[test]
    fn correction_shifts_the_clock() {
        let raw = FakeClock::new(1_000);
        let (clock, handle) = SkewClock::new(raw.clone());
        assert_eq!(clock.now(), 1_000);
        handle.correct(1_000, 1_400);
        assert_eq!(clock.now(), 1_400);
        raw.advance(15);
        assert_eq!(clock.now(), 1_415);
        assert_eq!(handle.offset(), 400);
    }

    #[test]
    fn corrections_accumulate() {
        let (clock, handle) = SkewClock::new(FakeClock::new(0));
        handle.correct(0, 10);
        handle.correct(10, 5);
        assert_eq!(clock.now(), 5);
    }
}
