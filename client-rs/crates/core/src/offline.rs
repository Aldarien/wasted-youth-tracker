//! Offline tracker (P3-4.5): a single failed request is tolerated; once the server has been
//! unreachable for longer than `offline_grace_period_seconds`, everything is doomed.
//!
//! Spec: `docs/client-behavior.md` section 5.1 (AHK `HandleOffline` L421-L435).

use crate::clock::Clock;

#[derive(Debug)]
pub struct OfflineTracker<C: Clock> {
    clock: C,
    grace_seconds: i64,
    last_success: i64,
    consecutive_failures: u32,
}

impl<C: Clock> OfflineTracker<C> {
    /// Startup counts as online, so the grace period runs from process start (CB-018).
    pub fn new(clock: C, offline_grace_period_seconds: i64) -> Self {
        let last_success = clock.now();
        Self {
            clock,
            grace_seconds: offline_grace_period_seconds,
            last_success,
            consecutive_failures: 0,
        }
    }

    /// A request succeeded: counters reset (CB-066, CB-108).
    pub fn record_success(&mut self) {
        self.last_success = self.clock.now();
        self.consecutive_failures = 0;
    }

    /// A request failed. Returns true when all sampled windows must be doomed (CB-100..104):
    /// at least 2 consecutive failures **and** strictly more than the grace period offline.
    pub fn record_failure(&mut self) -> bool {
        self.consecutive_failures = self.consecutive_failures.saturating_add(1);
        self.consecutive_failures >= 2 && self.offline_seconds() > self.grace_seconds
    }

    pub fn offline_seconds(&self) -> i64 {
        self.clock.now() - self.last_success
    }

    pub fn consecutive_failures(&self) -> u32 {
        self.consecutive_failures
    }

    /// The machine woke from standby or hibernation: the time since the last success says
    /// nothing about the network (it was off). Restart the offline measurement from now and
    /// forget earlier failures, so the first requests after resume - which often fail until the
    /// network is back - cannot doom anything on their own.
    pub fn resume(&mut self) {
        self.last_success = self.clock.now();
        self.consecutive_failures = 0;
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::clock::FakeClock;

    fn tracker() -> (FakeClock, OfflineTracker<FakeClock>) {
        let clock = FakeClock::new(10_000);
        (clock.clone(), OfflineTracker::new(clock, 60))
    }

    #[test]
    fn resume_restarts_the_offline_measurement() {
        let (clock, mut t) = tracker();
        clock.advance(3_600); // asleep for an hour
        t.resume();
        // Network not up yet: failures right after resume are tolerated...
        assert!(!t.record_failure());
        clock.advance(15);
        assert!(!t.record_failure());
        assert_eq!(t.offline_seconds(), 15);
        // ...until the outage really lasts longer than the grace period.
        clock.advance(46);
        assert!(t.record_failure());
    }

    #[test]
    fn resume_clears_earlier_failures() {
        let (clock, mut t) = tracker();
        clock.advance(100);
        t.record_failure();
        t.resume();
        assert_eq!(t.consecutive_failures(), 0);
        assert!(!t.record_failure());
    }

    #[test]
    fn cb100_single_failure_is_tolerated_even_when_long_offline() {
        let (clock, mut t) = tracker();
        clock.advance(600); // e.g. standby/resume
        assert!(!t.record_failure());
    }

    #[test]
    fn cb101_exactly_grace_is_not_enough() {
        let (clock, mut t) = tracker();
        assert!(!t.record_failure());
        clock.advance(60);
        assert!(!t.record_failure());
    }

    #[test]
    fn cb102_second_failure_past_grace_dooms_everything() {
        let (clock, mut t) = tracker();
        assert!(!t.record_failure());
        clock.advance(61);
        assert!(t.record_failure());
    }

    #[test]
    fn cb103_many_failures_within_grace_do_not_doom() {
        let (clock, mut t) = tracker();
        for _ in 0..10 {
            assert!(!t.record_failure());
            clock.advance(5);
        }
    }

    #[test]
    fn cb104_past_grace_but_only_one_failure_does_not_doom() {
        let (clock, mut t) = tracker();
        clock.advance(120);
        assert!(!t.record_failure());
    }

    #[test]
    fn cb105_keeps_signalling_while_offline() {
        // The caller dooms idempotently and only notifies for newly doomed windows.
        let (clock, mut t) = tracker();
        t.record_failure();
        clock.advance(61);
        assert!(t.record_failure());
        clock.advance(15);
        assert!(t.record_failure());
    }

    #[test]
    fn cb108_success_resets_counters() {
        let (clock, mut t) = tracker();
        t.record_failure();
        clock.advance(61);
        assert!(t.record_failure());
        t.record_success();
        assert_eq!(t.consecutive_failures(), 0);
        assert_eq!(t.offline_seconds(), 0);
        assert!(!t.record_failure());
    }

    #[test]
    fn cb018_server_down_at_startup_counts_from_start() {
        let (clock, mut t) = tracker();
        assert!(!t.record_failure());
        clock.advance(30);
        assert!(!t.record_failure());
        clock.advance(31);
        assert!(t.record_failure());
    }
}
