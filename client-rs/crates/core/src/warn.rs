//! Warning tracker (P3-4.3): warn once per limit when the remaining time is low.
//!
//! Spec: `docs/client-behavior.md` section 3 step 3 (AHK L266-L291). The AHK threshold of 300 s
//! was hard-coded (T4); here it is the configurable `warn_seconds`.

use std::collections::BTreeSet;

/// Default for `warn_seconds` (AHK L279).
pub const DEFAULT_WARN_SECONDS: i64 = 300;

#[derive(Debug, Clone)]
pub struct WarnTracker {
    warn_seconds: i64,
    warned: BTreeSet<u32>,
}

impl Default for WarnTracker {
    fn default() -> Self {
        Self::new(DEFAULT_WARN_SECONDS)
    }
}

impl WarnTracker {
    pub fn new(warn_seconds: i64) -> Self {
        Self {
            warn_seconds,
            warned: BTreeSet::new(),
        }
    }

    /// Is `remaining` in the "time low" band `0 < remaining <= warn_seconds`? (CB-042, CB-044)
    pub fn is_low(&self, remaining: i64) -> bool {
        remaining > 0 && remaining <= self.warn_seconds
    }

    pub fn is_warned(&self, limit_id: u32) -> bool {
        self.warned.contains(&limit_id)
    }

    /// Observe one limit in one sample. Returns true when a warning should be shown now.
    ///
    /// * `remaining > warn_seconds`: the flag is cleared so the limit warns again (CB-043, CB-053).
    /// * low and `has_active_titles`: warn the first time only (CB-051, CB-052, CB-054).
    /// * low without active titles: nothing, and the limit is not marked warned (CB-050).
    /// * `remaining <= 0`: the flag is left alone (spec section 3, last bullet).
    pub fn observe(&mut self, limit_id: u32, remaining: i64, has_active_titles: bool) -> bool {
        if remaining > self.warn_seconds {
            self.warned.remove(&limit_id);
            return false;
        }
        if !self.is_low(remaining) || !has_active_titles {
            return false;
        }
        self.warned.insert(limit_id)
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn cb042_300_is_low_inclusive() {
        let mut w = WarnTracker::default();
        assert!(w.observe(1, 300, true));
    }

    #[test]
    fn cb043_301_is_not_low_and_clears_flag() {
        let mut w = WarnTracker::default();
        assert!(w.observe(1, 300, true));
        assert!(!w.observe(1, 301, true));
        assert!(!w.is_warned(1));
    }

    #[test]
    fn cb044_one_second_is_low() {
        assert!(WarnTracker::default().observe(1, 1, true));
    }

    #[test]
    fn cb045_zero_is_not_low() {
        // Zero is time up (handled by the doom path), not time low.
        let mut w = WarnTracker::default();
        assert!(!w.observe(1, 0, true));
        assert!(!w.is_warned(1));
    }

    #[test]
    fn cb050_low_without_titles_does_not_warn_or_mark() {
        let mut w = WarnTracker::default();
        assert!(!w.observe(1, 100, false));
        assert!(!w.is_warned(1));
        // Warning appears later once a title becomes active.
        assert!(w.observe(1, 90, true));
    }

    #[test]
    fn cb051_cb052_warns_once() {
        let mut w = WarnTracker::default();
        assert!(w.observe(1, 200, true));
        assert!(!w.observe(1, 185, true));
        assert!(!w.observe(1, 170, true));
    }

    #[test]
    fn cb053_raised_then_low_again_warns_again() {
        let mut w = WarnTracker::default();
        assert!(w.observe(1, 200, true));
        assert!(!w.observe(1, 600, true));
        assert!(w.observe(1, 250, true));
    }

    #[test]
    fn cb054_new_title_for_warned_limit_does_not_rewarn() {
        let mut w = WarnTracker::default();
        assert!(w.observe(1, 200, true));
        // Same limit, a different title is now active: still just one warning per limit.
        assert!(!w.observe(1, 190, true));
    }

    #[test]
    fn limits_are_tracked_independently() {
        let mut w = WarnTracker::default();
        assert!(w.observe(1, 100, true));
        assert!(w.observe(2, 100, true));
    }

    #[test]
    fn low_then_up_keeps_flag() {
        let mut w = WarnTracker::default();
        assert!(w.observe(1, 100, true));
        assert!(!w.observe(1, 0, true));
        assert!(w.is_warned(1));
        assert!(!w.observe(1, -5, true));
        assert!(w.is_warned(1));
    }

    #[test]
    fn t4_warn_seconds_is_configurable() {
        let mut w = WarnTracker::new(60);
        assert!(!w.observe(1, 61, true));
        assert!(w.observe(1, 60, true));
    }
}
