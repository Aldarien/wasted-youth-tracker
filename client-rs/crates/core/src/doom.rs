//! Doomed-window tracker (P3-4.1): time up -> grace period -> close -> kill.
//!
//! Spec: `docs/client-behavior.md` sections 3.1 and 4 (AHK `DoomWindow` L437-L461,
//! `TerminateWindow` L94-L126, `TerminateProcess` L128-L137).

use std::collections::BTreeMap;

use crate::action::Action;
use crate::clock::Clock;

/// Timing parameters of the doom timeline.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct DoomSettings {
    /// Time before a doomed window is asked to close (`grace_period_seconds`, CB-001).
    pub grace_seconds: i64,
    /// Time a graceful close may take before the process is killed (`kill_after_seconds`).
    pub kill_after_seconds: i64,
}

impl Default for DoomSettings {
    fn default() -> Self {
        Self {
            grace_seconds: 30,
            kill_after_seconds: 10,
        }
    }
}

#[derive(Debug, Clone, Copy)]
enum Stage {
    /// Waiting for the grace period to end.
    Grace { close_at: i64 },
    /// Close was requested; kill if the window is still there at `kill_at`.
    Closing { kill_at: i64 },
}

#[derive(Debug, Clone)]
struct Doomed {
    title: String,
    stage: Stage,
}

#[derive(Debug)]
pub struct DoomTracker<C: Clock> {
    clock: C,
    settings: DoomSettings,
    windows: BTreeMap<u64, Doomed>,
    /// pid -> kill time.
    processes: BTreeMap<u32, i64>,
}

impl<C: Clock> DoomTracker<C> {
    pub fn new(clock: C, settings: DoomSettings) -> Self {
        Self {
            clock,
            settings,
            windows: BTreeMap::new(),
            processes: BTreeMap::new(),
        }
    }

    /// Doom a window id. Returns true if it was not doomed yet (CB-080, CB-081).
    /// `title` is the title the window had when doomed; `""` means "no title re-check" (CB-091).
    pub fn doom_window(&mut self, id: u64, title: &str) -> bool {
        if self.windows.contains_key(&id) {
            return false;
        }
        let close_at = self.clock.now() + self.settings.grace_seconds;
        self.windows.insert(
            id,
            Doomed {
                title: title.to_owned(),
                stage: Stage::Grace { close_at },
            },
        );
        true
    }

    /// Doom a watched process. The kill lands when a window kill would (CB-083, CB-084).
    pub fn doom_process(&mut self, pid: u32) -> bool {
        if self.processes.contains_key(&pid) {
            return false;
        }
        let kill_at =
            self.clock.now() + self.settings.grace_seconds + self.settings.kill_after_seconds;
        self.processes.insert(pid, kill_at);
        true
    }

    pub fn is_window_doomed(&self, id: u64) -> bool {
        self.windows.contains_key(&id)
    }

    pub fn is_process_doomed(&self, pid: u32) -> bool {
        self.processes.contains_key(&pid)
    }

    /// Advance the timeline to the clock's "now" and return the actions that became due.
    pub fn tick(&mut self) -> Vec<Action> {
        let now = self.clock.now();
        let mut actions = Vec::new();

        let ids: Vec<u64> = self.windows.keys().copied().collect();
        for id in ids {
            let Some(doomed) = self.windows.get_mut(&id) else {
                continue;
            };
            if let Stage::Grace { close_at } = doomed.stage {
                if now < close_at {
                    continue;
                }
                actions.push(Action::Close {
                    id,
                    title: doomed.title.clone(),
                });
                doomed.stage = Stage::Closing {
                    kill_at: close_at + self.settings.kill_after_seconds,
                };
            }
            if let Stage::Closing { kill_at } = doomed.stage {
                if now >= kill_at {
                    actions.push(Action::Kill { id });
                    self.windows.remove(&id);
                }
            }
        }

        let pids: Vec<u32> = self.processes.keys().copied().collect();
        for pid in pids {
            if self.processes[&pid] <= now {
                actions.push(Action::KillProcess { pid });
                self.processes.remove(&pid);
            }
        }
        actions
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::clock::FakeClock;

    fn tracker() -> (FakeClock, DoomTracker<FakeClock>) {
        let clock = FakeClock::new(1_000);
        (
            clock.clone(),
            DoomTracker::new(clock, DoomSettings::default()),
        )
    }

    #[test]
    fn cb080_doomed_window_closes_after_grace() {
        let (clock, mut t) = tracker();
        assert!(t.doom_window(5, "T"));
        clock.advance(29);
        assert!(t.tick().is_empty());
        clock.advance(1);
        assert_eq!(
            t.tick(),
            vec![Action::Close {
                id: 5,
                title: "T".into()
            }]
        );
    }

    #[test]
    fn cb081_doom_twice_does_not_rearm() {
        let (clock, mut t) = tracker();
        assert!(t.doom_window(5, "T"));
        clock.advance(15);
        assert!(!t.doom_window(5, "T"));
        clock.advance(15);
        // Original deadline (t0+30) still applies.
        assert_eq!(t.tick().len(), 1);
    }

    #[test]
    fn cb082_two_ids_each_get_a_timer() {
        let (clock, mut t) = tracker();
        assert!(t.doom_window(1, "T"));
        assert!(t.doom_window(2, "T"));
        clock.advance(30);
        assert_eq!(t.tick().len(), 2);
    }

    #[test]
    fn cb086_cb087_kill_follows_close_after_kill_after() {
        let (clock, mut t) = tracker();
        t.doom_window(5, "T");
        clock.advance(30);
        assert_eq!(t.tick().len(), 1);
        clock.advance(9);
        assert!(t.tick().is_empty());
        clock.advance(1);
        assert_eq!(t.tick(), vec![Action::Kill { id: 5 }]);
        assert!(!t.is_window_doomed(5));
    }

    #[test]
    fn cb083_cb084_process_killed_at_grace_plus_kill_after() {
        let (clock, mut t) = tracker();
        assert!(t.doom_process(77));
        assert!(!t.doom_process(77));
        clock.advance(39);
        assert!(t.tick().is_empty());
        clock.advance(1);
        assert_eq!(t.tick(), vec![Action::KillProcess { pid: 77 }]);
        assert!(!t.is_process_doomed(77));
    }

    #[test]
    fn cb085_window_and_process_both_armed() {
        let (clock, mut t) = tracker();
        assert!(t.doom_window(1, "T"));
        assert!(t.doom_process(9));
        clock.advance(40);
        // close, kill window, kill process
        assert_eq!(t.tick().len(), 3);
    }

    #[test]
    fn cb094_window_can_be_redoomed_after_timeline_ends() {
        let (clock, mut t) = tracker();
        t.doom_window(5, "T");
        clock.advance(40);
        t.tick();
        assert!(t.doom_window(5, "T"));
        clock.advance(29);
        assert!(t.tick().is_empty());
    }

    #[test]
    fn cb097_zero_kill_after_kills_in_same_tick() {
        let clock = FakeClock::new(0);
        let mut t = DoomTracker::new(
            clock.clone(),
            DoomSettings {
                grace_seconds: 30,
                kill_after_seconds: 0,
            },
        );
        t.doom_window(5, "T");
        clock.advance(30);
        assert_eq!(t.tick().len(), 2);
    }
}
