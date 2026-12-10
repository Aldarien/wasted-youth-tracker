//! The enforcement state machine: classifies limits per sample, dooms windows, warns, handles
//! offline operation and honors `disable_enforcement` (P3-4.6).
//!
//! Spec: `docs/client-behavior.md` section 3 (`DoTheThing` L194-L299), section 4 and section 5.1.
//! Everything is pure: the service feeds in samples/failures/ticks and executes the returned
//! [`Action`]s.

use std::collections::HashMap;

use crate::action::{Action, LimitTitle, SessionEnd};
use crate::clock::Clock;
use crate::doom::{DoomTracker, WindowLookup};
use crate::filter::{Config, Window};
use crate::offline::OfflineTracker;
use crate::warn::WarnTracker;

/// One limit from a successful `/rx` response, with the sampled titles it applies to.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct LimitStatus {
    pub id: u32,
    pub locked: bool,
    pub remaining: i64,
    pub total: i64,
    pub current_slot: String,
    pub next_slot: String,
    pub name: String,
    /// Titles of currently sampled windows this limit applies to (section 2 of the response).
    pub titles: Vec<String>,
}

/// How long a window of a blocked site or program stays open after it was found (the child gets
/// a moment to see the message). Much shorter than `grace_period_seconds`: the block is not about
/// running out of time.
pub const BLOCKED_GRACE_SECONDS: i64 = 5;
/// Warning before the PC is locked, signed out or shut down because the child came back after the
/// time was up.
pub const RETURN_WARNING_SECONDS: i64 = 30;
/// Extra seconds, after the usual grace and kill period, before the session is ended at the end of
/// the time (the windows are closed and the "time up" message was shown first).
pub const TIME_UP_EXTRA_SECONDS: i64 = 10;

/// What the enforcer does besides closing windows: the `enforcement` block of `/v1/config`.
#[derive(Debug, Clone, Copy, Default, PartialEq, Eq)]
pub struct Policy {
    pub time_up: SessionEnd,
    pub on_return: SessionEnd,
    /// The limit that means "no time left today"; without it neither action ever happens.
    pub total_limit_id: Option<u32>,
}

#[derive(Debug, Clone, Copy)]
struct PendingEnd {
    kind: SessionEnd,
    due_at: i64,
}

#[derive(Debug)]
pub struct Enforcer<C: Clock + Clone> {
    disable_enforcement: bool,
    clock: C,
    grace_seconds: i64,
    kill_after_seconds: i64,
    doom: DoomTracker<C>,
    warn: WarnTracker,
    offline: OfflineTracker<C>,
    policy: Policy,
    /// The first answer after this enforcer was created is the child signing in: "return".
    first_answer: bool,
    pending_end: Option<PendingEnd>,
    /// The time-up action already ran since the time ran out; it runs again only while the child
    /// still has something open (an unlocked PC, a sign-out that a program held up).
    ended: bool,
}

impl<C: Clock + Clone> Enforcer<C> {
    pub fn new(clock: C, config: &Config) -> Self {
        Self {
            disable_enforcement: config.disable_enforcement,
            grace_seconds: config.grace_period_seconds,
            kill_after_seconds: config.kill_after_seconds,
            doom: DoomTracker::new(clock.clone(), config.doom_settings()),
            warn: WarnTracker::new(config.warn_seconds),
            offline: OfflineTracker::new(clock.clone(), config.offline_grace_period_seconds),
            clock,
            policy: Policy::default(),
            first_answer: true,
            pending_end: None,
            ended: false,
        }
    }

    pub fn policy(&self) -> Policy {
        self.policy
    }

    /// The server's `enforcement` settings (applied when the config is read).
    pub fn set_policy(&mut self, policy: Policy) {
        if policy.time_up != self.policy.time_up {
            self.ended = false; // a newly chosen action has not run yet
        }
        self.policy = policy;
    }

    /// Windows of blocked sites or programs: doom them with the short blocked grace. Returns a
    /// [`Action::Blocked`] for the titles that were not doomed yet.
    pub fn block(&mut self, windows: &[Window]) -> Vec<Action> {
        let mut titles = Vec::new();
        for w in windows {
            let mut newly = false;
            for &id in &w.ids {
                newly |= self
                    .doom
                    .doom_window_after(id, &w.title, BLOCKED_GRACE_SECONDS);
            }
            if let Some(pid) = w.pid {
                newly |= self.doom.doom_process_after(pid, BLOCKED_GRACE_SECONDS);
            }
            if newly && !titles.contains(&w.title) {
                titles.push(w.title.clone());
            }
        }
        if titles.is_empty() {
            Vec::new()
        } else {
            vec![Action::Blocked(titles)]
        }
    }

    /// Looks at the total limit of a live (or cached) answer and schedules the end of the session.
    fn plan_session_end(&mut self, limits: &[LimitStatus]) -> Vec<Action> {
        let first = std::mem::replace(&mut self.first_answer, false);
        let Some(total_id) = self.policy.total_limit_id else {
            return Vec::new();
        };
        let Some(total) = limits.iter().find(|l| l.id == total_id) else {
            return Vec::new();
        };
        if total.remaining > 0 {
            // time was added (or it is a new day): whatever was planned no longer applies
            self.pending_end = None;
            self.ended = false;
            return Vec::new();
        }
        // Only activities that do not count against the total are open, and one of them still has
        // time on its own limit: the total running out does not end the session yet.
        let only_free_activities = total.titles.is_empty()
            && limits
                .iter()
                .any(|l| l.id != total_id && l.remaining > 0 && !l.titles.is_empty());
        if only_free_activities {
            self.pending_end = None;
            return Vec::new();
        }
        if self.pending_end.is_some() {
            return Vec::new();
        }
        let now = self.clock.now();
        let (kind, seconds) = if first && self.policy.on_return != SessionEnd::None {
            (self.policy.on_return, RETURN_WARNING_SECONDS)
        } else if self.policy.time_up != SessionEnd::None
            && (!self.ended || !total.titles.is_empty())
        {
            (
                self.policy.time_up,
                self.grace_seconds + self.kill_after_seconds + TIME_UP_EXTRA_SECONDS,
            )
        } else {
            return Vec::new();
        };
        self.pending_end = Some(PendingEnd {
            kind,
            due_at: now + seconds,
        });
        vec![Action::EndingSoon { kind, seconds }]
    }

    pub fn doom_tracker(&self) -> &DoomTracker<C> {
        &self.doom
    }

    /// A request succeeded and returned a valid response (CB-040..069).
    ///
    /// `windows` is the sample the request was built from. Limits are processed in ascending id
    /// order (CB-069). Offline dooms are cancelled first (CB-109).
    pub fn on_sample(&mut self, windows: &[Window], limits: &[LimitStatus]) -> Vec<Action> {
        self.offline.record_success();
        self.doom.cancel_offline();
        self.evaluate(windows, limits)
    }

    /// The server is unreachable but a cache classifies the sample (P3-10.3, CB-202..CB-205):
    /// `limits` come from the cache and are enforced exactly like a live answer, except that the
    /// offline measurement keeps running and offline dooms stay armed. The `unknown` windows the
    /// cache cannot classify follow the plain offline rule (CB-100..CB-107).
    pub fn on_cached(
        &mut self,
        windows: &[Window],
        limits: &[LimitStatus],
        unknown: &[Window],
    ) -> Vec<Action> {
        let mut actions = self.evaluate(windows, limits);
        actions.extend(self.on_failure(unknown));
        actions
    }

    fn evaluate(&mut self, windows: &[Window], limits: &[LimitStatus]) -> Vec<Action> {
        let by_title: HashMap<&str, &Window> =
            windows.iter().map(|w| (w.title.as_str(), w)).collect();
        let mut ordered: Vec<&LimitStatus> = limits.iter().collect();
        ordered.sort_by_key(|l| l.id);

        let mut time_up = Vec::new();
        let mut time_low = Vec::new();
        let mut newly_doomed = false;
        let mut newly_warned = false;

        for limit in ordered {
            // Titles unknown to the sample have no window to act on (CB-049, CB-065).
            let active: Vec<&Window> = limit
                .titles
                .iter()
                .filter_map(|t| by_title.get(t.as_str()).copied())
                .collect();
            let row = |w: &Window| LimitTitle {
                limit_id: limit.id,
                title: w.title.clone(),
            };
            if limit.remaining <= 0 {
                // CB-045, CB-046, CB-047
                for w in &active {
                    time_up.push(row(w));
                    newly_doomed |= self.doom_window(w, &w.title);
                }
            } else if self.warn.is_low(limit.remaining) {
                time_low.extend(active.iter().map(|w| row(w)));
            }
            newly_warned |= self
                .warn
                .observe(limit.id, limit.remaining, !active.is_empty());
        }

        let mut actions = Vec::new();
        if newly_warned {
            actions.push(Action::Warn(time_low));
        }
        if newly_doomed {
            actions.push(Action::AskClose(time_up));
        }
        actions.extend(self.plan_session_end(limits));
        actions
    }

    /// A request failed (CB-067, CB-100..107). Dooms every sampled window with an empty title
    /// (no title re-check) once the offline rule fires.
    pub fn on_failure(&mut self, windows: &[Window]) -> Vec<Action> {
        if !self.offline.record_failure() {
            return Vec::new();
        }
        let mut newly = false;
        for w in windows {
            for &id in &w.ids {
                newly |= self.doom.doom_window(id, "");
            }
            if let Some(pid) = w.pid {
                newly |= self.doom.doom_process_offline(pid);
            }
        }
        if newly {
            vec![Action::OfflineNotice]
        } else {
            Vec::new()
        }
    }

    /// The machine woke from standby/hibernation (P3-6.5): measure offline time from now. A
    /// single failed request after resume was already tolerated (CB-100); this also stops the
    /// second one from dooming everything because the success before standby is far in the past.
    pub fn on_resume(&mut self) {
        self.offline.resume();
    }

    /// Advance timers. With `disable_enforcement` nothing is closed or killed: the would-be
    /// action is reported as [`Action::Skipped`] instead (CB-014, CB-092, CB-093).
    pub fn tick(&mut self, windows: &dyn WindowLookup) -> Vec<Action> {
        let mut due = self.doom.tick(windows);
        if let Some(end) = self.pending_end {
            if self.clock.now() >= end.due_at {
                self.pending_end = None;
                self.ended = true;
                due.push(Action::EndSession(end.kind));
            }
        }
        if !self.disable_enforcement {
            return due;
        }
        due.into_iter()
            .map(|a| match a {
                Action::Close { id, title } => {
                    Action::Skipped(format!("enforcement disabled: close/kill '{title}' ({id})"))
                }
                Action::Kill { .. } => Action::Skipped("enforcement disabled: kill".to_owned()),
                Action::EndSession(kind) => Action::Skipped(format!(
                    "enforcement disabled: session would be {}",
                    kind.describe()
                )),
                Action::KillProcess { pid } => {
                    Action::Skipped(format!("enforcement disabled: kill process {pid}"))
                }
                other => other,
            })
            .collect()
    }

    fn doom_window(&mut self, w: &Window, title: &str) -> bool {
        let mut newly = false;
        for &id in &w.ids {
            newly |= self.doom.doom_window(id, title);
        }
        if let Some(pid) = w.pid {
            newly |= self.doom.doom_process(pid);
        }
        newly
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::clock::FakeClock;

    fn window(id: u64, title: &str) -> Window {
        Window {
            title: title.into(),
            ids: vec![id],
            process: "x.exe".into(),
            pid: None,
            path: None,
        }
    }

    fn limit(id: u32, remaining: i64, titles: &[&str]) -> LimitStatus {
        LimitStatus {
            id,
            locked: false,
            remaining,
            total: 3600,
            current_slot: String::new(),
            next_slot: String::new(),
            name: format!("L{id}"),
            titles: titles.iter().map(|t| (*t).to_owned()).collect(),
        }
    }

    fn lookup(ws: &[Window]) -> HashMap<u64, String> {
        ws.iter()
            .flat_map(|w| w.ids.iter().map(|&i| (i, w.title.clone())))
            .collect()
    }

    fn enforcer(config: &Config) -> (FakeClock, Enforcer<FakeClock>) {
        let clock = FakeClock::new(0);
        (clock.clone(), Enforcer::new(clock, config))
    }

    fn rows(pairs: &[(u32, &str)]) -> Vec<LimitTitle> {
        pairs
            .iter()
            .map(|(l, t)| LimitTitle {
                limit_id: *l,
                title: (*t).into(),
            })
            .collect()
    }

    #[test]
    fn cb040_plenty_of_time_emits_nothing() {
        let (_, mut e) = enforcer(&Config::default());
        let ws = [window(1, "Game")];
        assert!(e.on_sample(&ws, &[limit(1, 600, &["Game"])]).is_empty());
    }

    #[test]
    fn cb045_time_up_dooms_and_asks_to_close_then_closes_after_grace() {
        let (clock, mut e) = enforcer(&Config::default());
        let ws = [window(1, "Game")];
        let actions = e.on_sample(&ws, &[limit(1, 0, &["Game"])]);
        assert_eq!(actions, vec![Action::AskClose(rows(&[(1, "Game")]))]);
        clock.advance(30);
        assert_eq!(
            e.tick(&lookup(&ws)),
            vec![Action::Close {
                id: 1,
                title: "Game".into()
            }]
        );
        clock.advance(10);
        assert_eq!(e.tick(&lookup(&ws)), vec![Action::Kill { id: 1 }]);
    }

    #[test]
    fn cb047_two_limits_one_title_two_rows_one_doom() {
        let (clock, mut e) = enforcer(&Config::default());
        let ws = [window(1, "T")];
        let actions = e.on_sample(&ws, &[limit(2, -5, &["T"]), limit(1, 0, &["T"])]);
        // Rows follow limit id order (CB-069).
        assert_eq!(actions, vec![Action::AskClose(rows(&[(1, "T"), (2, "T")]))]);
        clock.advance(30);
        assert_eq!(e.tick(&lookup(&ws)).len(), 1);
    }

    #[test]
    fn cb048_up_for_one_limit_low_for_another() {
        let (_, mut e) = enforcer(&Config::default());
        let ws = [window(1, "T")];
        let actions = e.on_sample(&ws, &[limit(1, 0, &["T"]), limit(2, 100, &["T"])]);
        assert_eq!(
            actions,
            vec![
                Action::Warn(rows(&[(2, "T")])),
                Action::AskClose(rows(&[(1, "T")]))
            ]
        );
    }

    #[test]
    fn cb049_time_up_without_active_titles_does_nothing() {
        let (_, mut e) = enforcer(&Config::default());
        assert!(e.on_sample(&[], &[limit(1, 0, &[])]).is_empty());
        // Title not in the sample: nothing to doom either (CB-065).
        assert!(e.on_sample(&[], &[limit(1, 0, &["Gone"])]).is_empty());
    }

    #[test]
    fn cb051_cb052_low_warns_once_and_cb053_again_after_raise() {
        let (_, mut e) = enforcer(&Config::default());
        let ws = [window(1, "T")];
        assert_eq!(
            e.on_sample(&ws, &[limit(1, 200, &["T"])]),
            vec![Action::Warn(rows(&[(1, "T")]))]
        );
        assert!(e.on_sample(&ws, &[limit(1, 185, &["T"])]).is_empty());
        assert!(e.on_sample(&ws, &[limit(1, 600, &["T"])]).is_empty());
        assert_eq!(e.on_sample(&ws, &[limit(1, 200, &["T"])]).len(), 1);
    }

    #[test]
    fn cb050_low_without_titles_does_not_warn() {
        let (_, mut e) = enforcer(&Config::default());
        assert!(e.on_sample(&[], &[limit(1, 100, &[])]).is_empty());
    }

    #[test]
    fn warn_seconds_from_config_is_used() {
        let config = Config {
            warn_seconds: 60,
            ..Config::default()
        };
        let (_, mut e) = enforcer(&config);
        let ws = [window(1, "T")];
        assert!(e.on_sample(&ws, &[limit(1, 100, &["T"])]).is_empty());
        assert_eq!(e.on_sample(&ws, &[limit(1, 60, &["T"])]).len(), 1);
    }

    #[test]
    fn cb085_watched_process_is_doomed_by_pid() {
        let (clock, mut e) = enforcer(&Config::default());
        let ws = [Window {
            title: "Spotify".into(),
            ids: vec![],
            process: "spotify.exe".into(),
            pid: Some(77),
            path: None,
        }];
        e.on_sample(&ws, &[limit(1, 0, &["Spotify"])]);
        clock.advance(40);
        assert_eq!(e.tick(&lookup(&ws)), vec![Action::KillProcess { pid: 77 }]);
    }

    #[test]
    fn cb102_offline_dooms_all_windows_without_title_check() {
        let (clock, mut e) = enforcer(&Config::default());
        let ws = [window(1, "A"), window(2, "B")];
        assert!(e.on_failure(&ws).is_empty()); // first failure tolerated (CB-100)
        clock.advance(61);
        assert_eq!(e.on_failure(&ws), vec![Action::OfflineNotice]);
        // CB-105: nothing new, no repeat notice.
        clock.advance(15);
        assert!(e.on_failure(&ws).is_empty());
        // CB-091: the window may have a different title by now; it is still closed.
        let changed = HashMap::from([(1, "other".to_owned()), (2, "B".to_owned())]);
        let due = e.tick(&changed);
        assert_eq!(due.len(), 0, "grace period has not elapsed yet");
        clock.advance(15);
        assert_eq!(e.tick(&changed).len(), 2);
    }

    #[test]
    fn resume_after_standby_does_not_doom_on_the_first_failures() {
        let (clock, mut e) = enforcer(&Config::default());
        let ws = [window(1, "A")];
        e.on_sample(&ws, &[]);
        clock.advance(7_200); // standby
        e.on_resume();
        assert!(e.on_failure(&ws).is_empty());
        clock.advance(15);
        assert!(e.on_failure(&ws).is_empty(), "network still coming up");
        clock.advance(60);
        assert_eq!(e.on_failure(&ws), vec![Action::OfflineNotice]);
    }

    #[test]
    fn without_resume_the_same_standby_dooms_on_the_second_failure() {
        let (clock, mut e) = enforcer(&Config::default());
        let ws = [window(1, "A")];
        e.on_sample(&ws, &[]);
        clock.advance(7_200);
        assert!(e.on_failure(&ws).is_empty());
        clock.advance(15);
        assert_eq!(e.on_failure(&ws), vec![Action::OfflineNotice]);
    }

    #[test]
    fn cb106_new_window_while_offline_is_doomed_and_notified() {
        let (clock, mut e) = enforcer(&Config::default());
        let mut ws = vec![window(1, "A")];
        e.on_failure(&ws);
        clock.advance(61);
        assert_eq!(e.on_failure(&ws), vec![Action::OfflineNotice]);
        ws.push(window(2, "B"));
        assert_eq!(e.on_failure(&ws), vec![Action::OfflineNotice]);
    }

    #[test]
    fn cb107_offline_dooms_watched_process_by_pid() {
        let (clock, mut e) = enforcer(&Config::default());
        let ws = [Window {
            title: "A".into(),
            ids: vec![],
            process: "a.exe".into(),
            pid: Some(5),
            path: None,
        }];
        e.on_failure(&ws);
        clock.advance(61);
        assert_eq!(e.on_failure(&ws), vec![Action::OfflineNotice]);
        assert!(e.doom_tracker().is_process_doomed(5));
    }

    #[test]
    fn cb109_reconnect_cancels_offline_dooms() {
        let (clock, mut e) = enforcer(&Config::default());
        let ws = [window(1, "A")];
        e.on_failure(&ws);
        clock.advance(61);
        e.on_failure(&ws);
        // Server is back and says there is time left.
        assert!(e.on_sample(&ws, &[limit(1, 600, &["A"])]).is_empty());
        clock.advance(60);
        assert!(e.tick(&lookup(&ws)).is_empty());
    }

    #[test]
    fn cb109_reconnect_keeps_limit_based_dooms() {
        let (clock, mut e) = enforcer(&Config::default());
        let ws = [window(1, "A")];
        e.on_sample(&ws, &[limit(1, 0, &["A"])]);
        e.on_sample(&ws, &[limit(1, 0, &["A"])]);
        clock.advance(30);
        assert_eq!(e.tick(&lookup(&ws)).len(), 1);
    }

    fn disabled() -> Config {
        Config {
            disable_enforcement: true,
            ..Config::default()
        }
    }

    #[test]
    fn cb092_disabled_enforcement_never_closes_or_kills_windows() {
        let (clock, mut e) = enforcer(&disabled());
        let ws = [window(5, "Game")];
        e.on_sample(&ws, &[limit(1, 0, &["Game"])]);
        clock.advance(30);
        assert_eq!(
            e.tick(&lookup(&ws)),
            vec![Action::Skipped(
                "enforcement disabled: close/kill 'Game' (5)".into()
            )]
        );
        clock.advance(10);
        assert!(e
            .tick(&lookup(&ws))
            .iter()
            .all(|a| matches!(a, Action::Skipped(_))));
    }

    #[test]
    fn cb093_disabled_enforcement_never_kills_processes() {
        let (clock, mut e) = enforcer(&disabled());
        let ws = [Window {
            title: "A".into(),
            ids: vec![],
            process: "a.exe".into(),
            pid: Some(9),
            path: None,
        }];
        e.on_sample(&ws, &[limit(1, 0, &["A"])]);
        clock.advance(40);
        assert_eq!(
            e.tick(&lookup(&ws)),
            vec![Action::Skipped(
                "enforcement disabled: kill process 9".into()
            )]
        );
        assert!(!e.doom_tracker().is_process_doomed(9));
    }

    #[test]
    fn disabled_enforcement_never_emits_destructive_actions_offline() {
        let (clock, mut e) = enforcer(&disabled());
        let ws = [window(1, "A")];
        e.on_failure(&ws);
        clock.advance(61);
        e.on_failure(&ws);
        clock.advance(100);
        for a in e.tick(&lookup(&ws)) {
            assert!(
                !matches!(
                    a,
                    Action::Close { .. } | Action::Kill { .. } | Action::KillProcess { .. }
                ),
                "{a:?}"
            );
        }
    }

    #[test]
    fn cb202_cached_limit_used_up_offline_dooms_the_window_with_its_title() {
        let (clock, mut e) = enforcer(&Config::default());
        let ws = [window(1, "Game")];
        let actions = e.on_cached(&ws, &[limit(1, 0, &["Game"])], &[]);
        assert_eq!(actions, vec![Action::AskClose(rows(&[(1, "Game")]))]);
        assert!(e.doom_tracker().is_window_doomed(1));
        // The doom carries the title, so the kill-time re-check applies (unlike CB-102).
        clock.advance(30);
        assert!(matches!(
            e.tick(&lookup(&ws)).as_slice(),
            [Action::Close { id: 1, title }] if title == "Game"
        ));
    }

    #[test]
    fn cb205_cached_time_left_keeps_the_window_alive_while_offline() {
        let (clock, mut e) = enforcer(&Config::default());
        let ws = [window(1, "Game")];
        for _ in 0..10 {
            clock.advance(15);
            assert!(e
                .on_cached(&ws, &[limit(1, 900, &["Game"])], &[])
                .is_empty());
        }
        // 150 s offline, well past the grace period, and still nothing doomed.
        assert!(!e.doom_tracker().is_window_doomed(1));
    }

    #[test]
    fn cb204_unclassified_windows_follow_the_offline_rule() {
        let (clock, mut e) = enforcer(&Config::default());
        let ws = [window(1, "Game"), window(2, "New tab")];
        let limits = [limit(1, 900, &["Game"])];
        assert!(e.on_cached(&ws, &limits, &ws[1..]).is_empty());
        clock.advance(61);
        let actions = e.on_cached(&ws, &limits, &ws[1..]);
        assert_eq!(actions, vec![Action::OfflineNotice]);
        assert!(e.doom_tracker().is_window_doomed(2));
        assert!(!e.doom_tracker().is_window_doomed(1));
    }

    #[test]
    fn cached_evaluation_does_not_cancel_offline_dooms() {
        let (clock, mut e) = enforcer(&Config::default());
        let ws = [window(2, "New tab")];
        e.on_cached(&ws, &[], &ws);
        clock.advance(61);
        e.on_cached(&ws, &[], &ws);
        assert!(e.doom_tracker().is_window_doomed(2));
        clock.advance(15);
        e.on_cached(&ws, &[], &ws);
        assert!(e.doom_tracker().is_window_doomed(2));
    }
}

#[cfg(test)]
#[path = "enforcer_policy_tests.rs"]
mod policy_tests;
