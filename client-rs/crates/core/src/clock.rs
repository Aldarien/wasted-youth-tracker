//! Time source abstraction so enforcement logic can be tested deterministically.

use std::sync::atomic::{AtomicI64, Ordering};
use std::sync::Arc;
use std::time::{SystemTime, UNIX_EPOCH};

/// A source of "now", in whole seconds since the Unix epoch.
pub trait Clock {
    fn now(&self) -> i64;
}

/// The real wall clock.
#[derive(Debug, Clone, Copy, Default)]
pub struct SystemClock;

impl Clock for SystemClock {
    fn now(&self) -> i64 {
        SystemTime::now()
            .duration_since(UNIX_EPOCH)
            .map(|d| i64::try_from(d.as_secs()).unwrap_or(i64::MAX))
            .unwrap_or(0)
    }
}

/// A clock that only moves when told to. Clones share the same time, so a test can keep one
/// handle and give another to the code under test.
#[derive(Debug, Clone, Default)]
pub struct FakeClock {
    now: Arc<AtomicI64>,
}

impl FakeClock {
    pub fn new(start: i64) -> Self {
        Self {
            now: Arc::new(AtomicI64::new(start)),
        }
    }

    pub fn advance(&self, seconds: i64) {
        self.now.fetch_add(seconds, Ordering::SeqCst);
    }

    pub fn set(&self, now: i64) {
        self.now.store(now, Ordering::SeqCst);
    }
}

impl Clock for FakeClock {
    fn now(&self) -> i64 {
        self.now.load(Ordering::SeqCst)
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn fake_clock_starts_at_given_time() {
        assert_eq!(FakeClock::new(1_000).now(), 1_000);
    }

    #[test]
    fn fake_clock_advances_and_sets() {
        let clock = FakeClock::new(100);
        clock.advance(15);
        assert_eq!(clock.now(), 115);
        clock.set(7);
        assert_eq!(clock.now(), 7);
    }

    #[test]
    fn fake_clock_clones_share_time() {
        let clock = FakeClock::new(0);
        let other = clock.clone();
        clock.advance(30);
        assert_eq!(other.now(), 30);
    }

    #[test]
    fn fake_clock_can_go_backwards_via_set() {
        let clock = FakeClock::new(500);
        clock.set(400);
        assert_eq!(clock.now(), 400);
    }

    #[test]
    fn system_clock_is_after_2020() {
        assert!(SystemClock.now() > 1_577_836_800);
    }

    #[test]
    fn clock_usable_as_trait_object() {
        let clock: Box<dyn Clock> = Box::new(FakeClock::new(42));
        assert_eq!(clock.now(), 42);
    }
}
