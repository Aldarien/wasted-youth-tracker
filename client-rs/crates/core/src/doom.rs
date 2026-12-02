//! Doomed-window tracker (P3-4.1) with the title-match guard (P3-4.2):
//! time up -> grace period -> close -> kill.
//!
//! Spec: `docs/client-behavior.md` sections 3.1 and 4 (AHK `DoomWindow` L437-L461,
//! `TerminateWindow` L94-L126, `TerminateProcess` L128-L137).

use std::collections::{BTreeMap, HashMap};

use crate::action::Action;
use crate::clock::Clock;

/// Read-only view of the windows that exist right now, supplied by the adapter at tick time.
pub trait WindowLookup {
    /// Current title of the window, or `None` if it no longer exists.
    fn title(&self, id: u64) -> Option<String>;
}

impl WindowLookup for HashMap<u64, String> {
    fn title(&self, id: u64) -> Option<String> {
        self.get(&id).cloned()
    }
}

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
    /// pid -> (kill time, doomed while offline).
    processes: BTreeMap<u32, (i64, bool)>,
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

    /// Like [`doom_window`](Self::doom_window) with its own grace period (a blocked site or
    /// program is closed after a few seconds, not after the usual `grace_period_seconds`). A window
    /// that is already doomed keeps its timeline, but never a later one than this.
    pub fn doom_window_after(&mut self, id: u64, title: &str, grace_seconds: i64) -> bool {
        let close_at = self.clock.now() + grace_seconds;
        match self.windows.get_mut(&id) {
            Some(d) => {
                if let Stage::Grace { close_at: current } = &mut d.stage {
                    *current = (*current).min(close_at);
                }
                false
            }
            None => {
                self.windows.insert(
                    id,
                    Doomed {
                        title: title.to_owned(),
                        stage: Stage::Grace { close_at },
                    },
                );
                true
            }
        }
    }

    /// Doom a watched process after `grace_seconds` plus the kill period, like a blocked window.
    pub fn doom_process_after(&mut self, pid: u32, grace_seconds: i64) -> bool {
        if self.processes.contains_key(&pid) {
            return false;
        }
        let kill_at = self.clock.now() + grace_seconds + self.settings.kill_after_seconds;
        self.processes.insert(pid, (kill_at, false));
        true
    }

    /// Doom a watched process. The kill lands when a window kill would (CB-083, CB-084).
    pub fn doom_process(&mut self, pid: u32) -> bool {
        self.doom_process_inner(pid, false)
    }

    /// Like [`doom_process`](Self::doom_process), but the doom can be cancelled by
    /// [`cancel_offline`](Self::cancel_offline).
    pub fn doom_process_offline(&mut self, pid: u32) -> bool {
        self.doom_process_inner(pid, true)
    }

    fn doom_process_inner(&mut self, pid: u32, offline: bool) -> bool {
        if self.processes.contains_key(&pid) {
            return false;
        }
        let kill_at =
            self.clock.now() + self.settings.grace_seconds + self.settings.kill_after_seconds;
        self.processes.insert(pid, (kill_at, offline));
        true
    }

    /// Cancel every doom that came from offline dooming (empty title / offline processes) that
    /// has not reached its close step yet. Used when the server is reachable again (CB-109:
    /// resolves AHK behavior that still closed such windows).
    pub fn cancel_offline(&mut self) {
        self.windows
            .retain(|_, d| !(d.title.is_empty() && matches!(d.stage, Stage::Grace { .. })));
        self.processes.retain(|_, (_, offline)| !*offline);
    }

    pub fn is_window_doomed(&self, id: u64) -> bool {
        self.windows.contains_key(&id)
    }

    pub fn is_process_doomed(&self, pid: u32) -> bool {
        self.processes.contains_key(&pid)
    }

    /// Advance the timeline to the clock's "now" and return the actions that became due.
    ///
    /// Title guard (P3-4.2, CB-088..091): at the end of the grace period a window is only closed
    /// if it still exists and its title equals the doomed title (case-sensitive). A mismatch
    /// means the user moved on (e.g. another browser tab), so the doom is dropped and the window
    /// is re-doomed at the next sample if it is still over its limit. An empty doomed title
    /// (offline dooming) skips the title check.
    pub fn tick(&mut self, windows: &dyn WindowLookup) -> Vec<Action> {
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
                let current = windows.title(id);
                let still_matches = if doomed.title.is_empty() {
                    current.is_some()
                } else {
                    current.as_deref() == Some(doomed.title.as_str())
                };
                if !still_matches {
                    self.windows.remove(&id);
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
                    // Only kill if the window survived the graceful close (CB-086, CB-087).
                    if windows.title(id).is_some() {
                        actions.push(Action::Kill { id });
                    }
                    self.windows.remove(&id);
                }
            }
        }

        let pids: Vec<u32> = self.processes.keys().copied().collect();
        for pid in pids {
            if self.processes[&pid].0 <= now {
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

    fn present(id: u64, title: &str) -> HashMap<u64, String> {
        HashMap::from([(id, title.to_owned())])
    }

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
        assert!(t.tick(&present(5, "T")).is_empty());
        clock.advance(1);
        assert_eq!(
            t.tick(&present(5, "T")),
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
        assert_eq!(t.tick(&present(5, "T")).len(), 1);
    }

    #[test]
    fn cb082_two_ids_each_get_a_timer() {
        let (clock, mut t) = tracker();
        assert!(t.doom_window(1, "T"));
        assert!(t.doom_window(2, "T"));
        clock.advance(30);
        let both = HashMap::from([(1, "T".to_owned()), (2, "T".to_owned())]);
        assert_eq!(t.tick(&both).len(), 2);
    }

    #[test]
    fn cb086_cb087_kill_follows_close_after_kill_after() {
        let (clock, mut t) = tracker();
        t.doom_window(5, "T");
        clock.advance(30);
        assert_eq!(t.tick(&present(5, "T")).len(), 1);
        clock.advance(9);
        assert!(t.tick(&present(5, "T")).is_empty());
        clock.advance(1);
        assert_eq!(t.tick(&present(5, "T")), vec![Action::Kill { id: 5 }]);
        assert!(!t.is_window_doomed(5));
    }

    #[test]
    fn cb086_window_gone_after_close_is_not_killed() {
        let (clock, mut t) = tracker();
        t.doom_window(5, "T");
        clock.advance(30);
        assert_eq!(t.tick(&present(5, "T")).len(), 1);
        clock.advance(10);
        assert!(t.tick(&HashMap::new()).is_empty());
        assert!(!t.is_window_doomed(5));
    }

    #[test]
    fn cb083_cb084_process_killed_at_grace_plus_kill_after() {
        let (clock, mut t) = tracker();
        assert!(t.doom_process(77));
        assert!(!t.doom_process(77));
        clock.advance(39);
        assert!(t.tick(&HashMap::new()).is_empty());
        clock.advance(1);
        // CB-095: no title check for processes.
        assert_eq!(
            t.tick(&HashMap::new()),
            vec![Action::KillProcess { pid: 77 }]
        );
        assert!(!t.is_process_doomed(77));
    }

    #[test]
    fn cb085_window_and_process_both_armed() {
        let (clock, mut t) = tracker();
        assert!(t.doom_window(1, "T"));
        assert!(t.doom_process(9));
        clock.advance(40);
        // close, kill window, kill process
        assert_eq!(t.tick(&present(1, "T")).len(), 3);
    }

    #[test]
    fn cb088_title_changed_means_no_close_and_doom_cleared() {
        let (clock, mut t) = tracker();
        t.doom_window(5, "Tab A");
        clock.advance(30);
        assert!(t.tick(&present(5, "Tab B")).is_empty());
        assert!(!t.is_window_doomed(5));
    }

    #[test]
    fn cb089_window_already_gone_is_dropped() {
        let (clock, mut t) = tracker();
        t.doom_window(5, "T");
        clock.advance(30);
        assert!(t.tick(&HashMap::new()).is_empty());
        assert!(!t.is_window_doomed(5));
    }

    #[test]
    fn cb090_title_compare_is_case_sensitive() {
        let (clock, mut t) = tracker();
        t.doom_window(5, "Game");
        clock.advance(30);
        assert!(t.tick(&present(5, "game")).is_empty());
    }

    #[test]
    fn cb091_empty_doomed_title_skips_the_check() {
        let (clock, mut t) = tracker();
        t.doom_window(5, "");
        clock.advance(30);
        assert_eq!(
            t.tick(&present(5, "Anything")),
            vec![Action::Close {
                id: 5,
                title: String::new()
            }]
        );
    }

    #[test]
    fn cb094_window_can_be_redoomed_after_timeline_ends() {
        let (clock, mut t) = tracker();
        t.doom_window(5, "T");
        clock.advance(40);
        t.tick(&present(5, "T"));
        assert!(t.doom_window(5, "T"));
        clock.advance(29);
        assert!(t.tick(&present(5, "T")).is_empty());
    }

    #[test]
    fn cb094_redoomed_after_title_mismatch_gets_new_grace() {
        let (clock, mut t) = tracker();
        t.doom_window(5, "A");
        clock.advance(30);
        t.tick(&present(5, "B"));
        assert!(t.doom_window(5, "B"));
        clock.advance(29);
        assert!(t.tick(&present(5, "B")).is_empty());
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
        assert_eq!(t.tick(&present(5, "T")).len(), 2);
    }
}
