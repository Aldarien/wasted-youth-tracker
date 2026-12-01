//! Which sessions need a helper, and keeping one running in each (P3-8.5).
//!
//! The decisions (which sessions are wanted, when a dead helper is restarted, how fast) are pure
//! and tested here with fakes; `win_sessions` is the thin Windows layer
//! (`WTSEnumerateSessions`, `WTSQueryUserToken`, `CreateProcessAsUser`).

use std::collections::BTreeMap;

/// Connection state of a terminal-services session (the interesting subset of `WTS_CONNECTSTATE_CLASS`).
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum SessionState {
    /// Attached to the console or an RDP client, a user at the screen.
    Active,
    /// Connected but not (yet) logged on.
    Connected,
    /// Logged on, no display attached (an RDP window was closed, fast user switching). The
    /// user's programs keep running, so the helper must too.
    Disconnected,
    /// Listener, idle, reset, shutting down...: nothing to serve.
    Other,
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct SessionInfo {
    pub id: u32,
    pub state: SessionState,
    /// A user is logged on (the session has a user name).
    pub has_user: bool,
}

impl SessionInfo {
    /// Session 0 is the services session; sessions without a user have nobody to show things to.
    pub fn wants_helper(&self) -> bool {
        self.id != 0
            && self.has_user
            && matches!(
                self.state,
                SessionState::Active | SessionState::Connected | SessionState::Disconnected
            )
    }
}

/// The session whose account is tracked: the console session when a user is on it, otherwise
/// the first other session with an active user (a lone RDP user).
pub fn pick_active(console: Option<u32>, sessions: &[SessionInfo]) -> Option<u32> {
    let usable = |s: &&SessionInfo| s.wants_helper() && s.state == SessionState::Active;
    console
        .and_then(|c| sessions.iter().filter(usable).find(|s| s.id == c))
        .or_else(|| sessions.iter().find(usable))
        .map(|s| s.id)
}

/// The active session as published by the thread that runs the [`Spawner`]; read by the hub.
#[derive(Debug, Clone)]
pub struct SharedSession {
    active: std::sync::Arc<std::sync::atomic::AtomicU32>,
    /// Sessions of logged-on users without a display.
    disconnected: std::sync::Arc<std::sync::Mutex<Vec<u32>>>,
}

const NO_SESSION: u32 = u32::MAX;

impl Default for SharedSession {
    fn default() -> Self {
        Self {
            active: std::sync::Arc::new(std::sync::atomic::AtomicU32::new(NO_SESSION)),
            disconnected: std::sync::Arc::default(),
        }
    }
}

impl SharedSession {
    pub fn set(&self, session: Option<u32>) {
        self.active.store(
            session.unwrap_or(NO_SESSION),
            std::sync::atomic::Ordering::Relaxed,
        );
    }

    /// Publish which sessions have a user but no display (CB-312).
    pub fn set_sessions(&self, sessions: &[SessionInfo]) {
        let ids = sessions
            .iter()
            .filter(|s| s.wants_helper() && s.state == SessionState::Disconnected)
            .map(|s| s.id)
            .collect();
        *self
            .disconnected
            .lock()
            .unwrap_or_else(std::sync::PoisonError::into_inner) = ids;
    }
}

impl crate::hub::SessionSource for SharedSession {
    fn active_session(&self) -> Option<u32> {
        match self.active.load(std::sync::atomic::Ordering::Relaxed) {
            NO_SESSION => None,
            s => Some(s),
        }
    }

    fn is_disconnected(&self, session: u32) -> bool {
        self.disconnected
            .lock()
            .unwrap_or_else(std::sync::PoisonError::into_inner)
            .contains(&session)
    }
}

pub trait SessionLister {
    fn sessions(&self) -> Result<Vec<SessionInfo>, String>;
}

/// Starts helper processes. One helper per session; the launcher remembers the process.
pub trait HelperLauncher {
    /// Start the helper in `session` as that session's user. Returns the process id.
    fn launch(&mut self, session: u32) -> Result<u32, String>;
    /// Is the helper this launcher started in `session` still alive?
    fn is_running(&mut self, session: u32) -> bool;
    /// Drop what is remembered about `session` (it is gone). Does not kill anything.
    fn forget(&mut self, session: u32);
}

/// A helper that ran at least this long was healthy: its death does not count as a crash loop.
pub const STABLE_SECONDS: i64 = 30;
/// Longest wait between restarts of a helper that keeps dying.
pub const MAX_BACKOFF_SECONDS: i64 = 60;

/// Seconds to wait before restart number `quick_failures + 1`: 0, 2, 4, 8, ... capped.
pub fn backoff_seconds(quick_failures: u32) -> i64 {
    match quick_failures {
        0 => 0,
        n => (1i64 << n.min(6)).min(MAX_BACKOFF_SECONDS),
    }
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub enum SpawnEvent {
    Launched { session: u32, pid: u32 },
    Died { session: u32, after_seconds: i64 },
    LaunchFailed { session: u32, error: String },
    SessionGone { session: u32 },
}

#[derive(Debug, Default)]
struct Entry {
    /// When the current helper was launched (`None`: none running).
    started_at: Option<i64>,
    quick_failures: u32,
    next_try_at: i64,
}

#[derive(Debug)]
pub struct Spawner<S: SessionLister, L: HelperLauncher> {
    lister: S,
    launcher: L,
    entries: BTreeMap<u32, Entry>,
    last: Vec<SessionInfo>,
}

impl<S: SessionLister, L: HelperLauncher> Spawner<S, L> {
    pub fn new(lister: S, launcher: L) -> Self {
        Self {
            lister,
            launcher,
            entries: BTreeMap::new(),
            last: Vec::new(),
        }
    }

    pub fn launcher(&self) -> &L {
        &self.launcher
    }

    /// The session list seen by the last successful [`Self::tick`].
    pub fn last_sessions(&self) -> &[SessionInfo] {
        &self.last
    }

    /// One pass at wall-clock second `now`: forget vanished sessions, notice dead helpers, start
    /// missing ones (respecting the backoff).
    pub fn tick(&mut self, now: i64) -> Vec<SpawnEvent> {
        let mut events = Vec::new();
        let sessions = match self.lister.sessions() {
            Ok(s) => s,
            Err(e) => {
                log::warn!("listing sessions failed: {e}");
                return events;
            }
        };
        self.last = sessions.clone();
        let wanted: Vec<u32> = sessions
            .iter()
            .filter(|s| s.wants_helper())
            .map(|s| s.id)
            .collect();

        let gone: Vec<u32> = self
            .entries
            .keys()
            .copied()
            .filter(|id| !wanted.contains(id))
            .collect();
        for session in gone {
            self.entries.remove(&session);
            self.launcher.forget(session);
            events.push(SpawnEvent::SessionGone { session });
        }

        for session in wanted {
            let entry = self.entries.entry(session).or_default();
            if let Some(started) = entry.started_at {
                if self.launcher.is_running(session) {
                    if now - started >= STABLE_SECONDS {
                        entry.quick_failures = 0;
                    }
                    continue;
                }
                let lived = now - started;
                entry.started_at = None;
                entry.quick_failures = if lived >= STABLE_SECONDS {
                    0
                } else {
                    entry.quick_failures + 1
                };
                entry.next_try_at = now + backoff_seconds(entry.quick_failures);
                events.push(SpawnEvent::Died {
                    session,
                    after_seconds: lived,
                });
            }
            if now < entry.next_try_at {
                continue;
            }
            match self.launcher.launch(session) {
                Ok(pid) => {
                    entry.started_at = Some(now);
                    events.push(SpawnEvent::Launched { session, pid });
                }
                Err(error) => {
                    entry.quick_failures += 1;
                    entry.next_try_at = now + backoff_seconds(entry.quick_failures);
                    events.push(SpawnEvent::LaunchFailed { session, error });
                }
            }
        }
        events
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::cell::RefCell;
    use std::collections::BTreeSet;
    use std::rc::Rc;

    #[derive(Default)]
    struct World {
        sessions: Vec<SessionInfo>,
        running: BTreeSet<u32>,
        launches: Vec<u32>,
        forgotten: Vec<u32>,
        fail_launch: bool,
        next_pid: u32,
    }

    #[derive(Clone, Default)]
    struct Fake(Rc<RefCell<World>>);

    impl SessionLister for Fake {
        fn sessions(&self) -> Result<Vec<SessionInfo>, String> {
            Ok(self.0.borrow().sessions.clone())
        }
    }

    impl HelperLauncher for Fake {
        fn launch(&mut self, session: u32) -> Result<u32, String> {
            let mut w = self.0.borrow_mut();
            if w.fail_launch {
                return Err("no token".into());
            }
            w.launches.push(session);
            w.running.insert(session);
            w.next_pid += 1;
            Ok(1000 + w.next_pid)
        }

        fn is_running(&mut self, session: u32) -> bool {
            self.0.borrow().running.contains(&session)
        }

        fn forget(&mut self, session: u32) {
            self.0.borrow_mut().forgotten.push(session);
        }
    }

    fn session(id: u32, state: SessionState, has_user: bool) -> SessionInfo {
        SessionInfo {
            id,
            state,
            has_user,
        }
    }

    fn spawner(sessions: Vec<SessionInfo>) -> (Spawner<Fake, Fake>, Fake) {
        let fake = Fake::default();
        fake.0.borrow_mut().sessions = sessions;
        (Spawner::new(fake.clone(), fake.clone()), fake)
    }

    #[test]
    fn only_real_user_sessions_get_a_helper() {
        let (mut sp, fake) = spawner(vec![
            session(0, SessionState::Active, true), // services session
            session(1, SessionState::Active, true),
            session(2, SessionState::Disconnected, true), // RDP window closed
            session(3, SessionState::Active, false),      // logon screen, nobody there
            session(4, SessionState::Connected, false),
            session(65536, SessionState::Other, false), // listener
            session(5, SessionState::Other, true),
        ]);
        let events = sp.tick(100);
        assert_eq!(fake.0.borrow().launches, vec![1, 2]);
        assert_eq!(events.len(), 2);
    }

    #[test]
    fn a_running_helper_is_left_alone() {
        let (mut sp, fake) = spawner(vec![session(1, SessionState::Active, true)]);
        sp.tick(0);
        for t in 1..200 {
            assert!(sp.tick(t).is_empty());
        }
        assert_eq!(fake.0.borrow().launches, vec![1]);
    }

    #[test]
    fn a_killed_helper_is_restarted_at_once_if_it_was_healthy() {
        let (mut sp, fake) = spawner(vec![session(1, SessionState::Active, true)]);
        sp.tick(0);
        sp.tick(STABLE_SECONDS + 5);
        fake.0.borrow_mut().running.clear(); // the child killed it
        let events = sp.tick(STABLE_SECONDS + 6);
        assert!(matches!(events[0], SpawnEvent::Died { session: 1, .. }));
        assert!(matches!(events[1], SpawnEvent::Launched { session: 1, .. }));
        assert_eq!(fake.0.borrow().launches, vec![1, 1]);
    }

    #[test]
    fn a_crash_loop_backs_off_and_recovers_after_a_stable_run() {
        let (mut sp, fake) = spawner(vec![session(1, SessionState::Active, true)]);
        let mut now = 0;
        sp.tick(now); // launch #1
        let mut launches_seen = 1;
        let mut waits = Vec::new();
        for _ in 0..8 {
            fake.0.borrow_mut().running.clear(); // dies immediately
            let died_at = now;
            // Step one second at a time until it is launched again.
            loop {
                now += 1;
                if sp
                    .tick(now)
                    .iter()
                    .any(|e| matches!(e, SpawnEvent::Launched { .. }))
                {
                    break;
                }
                assert!(now - died_at < 200);
            }
            launches_seen += 1;
            waits.push(now - died_at);
        }
        assert_eq!(fake.0.borrow().launches.len(), launches_seen);
        // The death is noticed one tick later, then the backoff 2, 4, 8, 16, 32, 60, 60 applies.
        assert_eq!(waits, vec![3, 5, 9, 17, 33, 61, 61, 61]);

        // A helper that then lives long enough starts over from "restart at once".
        now += STABLE_SECONDS + 1;
        sp.tick(now);
        fake.0.borrow_mut().running.clear();
        let events = sp.tick(now + 1);
        assert!(events
            .iter()
            .any(|e| matches!(e, SpawnEvent::Launched { .. })));
    }

    #[test]
    fn launch_failures_back_off_too() {
        let (mut sp, fake) = spawner(vec![session(1, SessionState::Active, true)]);
        fake.0.borrow_mut().fail_launch = true;
        assert!(matches!(
            sp.tick(0)[0],
            SpawnEvent::LaunchFailed { session: 1, .. }
        ));
        assert!(sp.tick(1).is_empty(), "2 s backoff");
        assert!(matches!(sp.tick(2)[0], SpawnEvent::LaunchFailed { .. }));
        assert!(sp.tick(5).is_empty(), "4 s backoff");
        fake.0.borrow_mut().fail_launch = false;
        assert!(matches!(sp.tick(6)[0], SpawnEvent::Launched { .. }));
    }

    #[test]
    fn a_session_that_ends_is_forgotten_and_a_new_one_starts_clean() {
        let (mut sp, fake) = spawner(vec![session(1, SessionState::Active, true)]);
        sp.tick(0);
        fake.0.borrow_mut().sessions.clear();
        fake.0.borrow_mut().running.clear();
        let events = sp.tick(1);
        assert_eq!(events, vec![SpawnEvent::SessionGone { session: 1 }]);
        assert_eq!(fake.0.borrow().forgotten, vec![1]);
        // The id is reused by the next logon: launched immediately, no inherited backoff.
        fake.0.borrow_mut().sessions = vec![session(1, SessionState::Active, true)];
        assert!(matches!(sp.tick(2)[0], SpawnEvent::Launched { .. }));
    }

    #[test]
    fn logoff_without_the_session_disappearing_stops_respawning() {
        let (mut sp, fake) = spawner(vec![session(1, SessionState::Active, true)]);
        sp.tick(0);
        // The user logs off: the session is still listed for a moment, without a user.
        fake.0.borrow_mut().sessions = vec![session(1, SessionState::Active, false)];
        fake.0.borrow_mut().running.clear();
        sp.tick(1);
        sp.tick(10);
        assert_eq!(fake.0.borrow().launches, vec![1]);
    }

    #[test]
    fn a_failing_session_list_changes_nothing() {
        struct Broken;
        impl SessionLister for Broken {
            fn sessions(&self) -> Result<Vec<SessionInfo>, String> {
                Err("rpc down".into())
            }
        }
        let fake = Fake::default();
        let mut sp = Spawner::new(Broken, fake.clone());
        assert!(sp.tick(0).is_empty());
        assert!(fake.0.borrow().launches.is_empty());
    }

    #[test]
    fn the_console_session_is_tracked_else_the_lone_active_one() {
        let s = vec![
            session(0, SessionState::Active, true),
            session(2, SessionState::Active, true),
            session(3, SessionState::Active, true),
            session(4, SessionState::Disconnected, true),
        ];
        assert_eq!(pick_active(Some(3), &s), Some(3));
        assert_eq!(pick_active(None, &s), Some(2));
        // Console without a user (logon screen): fall back to the RDP user.
        let s = vec![
            session(1, SessionState::Active, false),
            session(2, SessionState::Active, true),
        ];
        assert_eq!(pick_active(Some(1), &s), Some(2));
        assert_eq!(
            pick_active(Some(1), &[session(1, SessionState::Active, false)]),
            None
        );
        // A disconnected console session is not "in front".
        assert_eq!(
            pick_active(Some(1), &[session(1, SessionState::Disconnected, true)]),
            None
        );
    }

    #[test]
    fn shared_session_publishes_and_clears() {
        use crate::hub::SessionSource as _;
        let s = SharedSession::default();
        assert_eq!(s.active_session(), None);
        s.set(Some(2));
        assert_eq!(s.clone().active_session(), Some(2));
        s.set(None);
        assert_eq!(s.active_session(), None);
    }

    #[test]
    fn shared_session_publishes_disconnected_sessions() {
        use crate::hub::SessionSource as _;
        let s = SharedSession::default();
        s.set_sessions(&[
            session(1, SessionState::Active, true),
            session(2, SessionState::Disconnected, true),
            session(3, SessionState::Disconnected, false),
        ]);
        assert!(!s.is_disconnected(1));
        assert!(s.clone().is_disconnected(2));
        assert!(!s.is_disconnected(3), "no user: not a tracked session");
    }

    #[test]
    fn last_sessions_is_the_latest_listing() {
        let (mut sp, _fake) = spawner(vec![session(1, SessionState::Active, true)]);
        assert!(sp.last_sessions().is_empty());
        sp.tick(0);
        assert_eq!(sp.last_sessions().len(), 1);
    }

    #[test]
    fn backoff_table() {
        let t: Vec<i64> = (0..9).map(backoff_seconds).collect();
        assert_eq!(t, vec![0, 2, 4, 8, 16, 32, 60, 60, 60]);
    }
}
