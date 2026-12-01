//! Th main loop (P3-6.2, P3-6.4): sample the desktop, post `/v1/rx`, apply the answer to the
//! enforcement state machine and execute the resulting actions.
//!
//! All I/O is behind traits ([`Transport`], [`Desktop`], [`AccountSource`], [`Sleeper`], the
//! clock), so the whole loop runs on any platform with fakes. [`Runner::step`] is one iteration
//! of about one second: it samples when due and always advances the doom timers.

use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::mpsc::{Receiver, RecvTimeoutError};
use std::sync::Arc;
use std::time::Duration;

use wyt_core::protocol::{AccountRef, ConfigResponse, RxRequest, RxResponse, RxWindow, Slot};
use wyt_core::signing::NonceSource;
use wyt_core::{Action, Clock, Config, Enforcer, LimitStatus, ProcessFilter, Window, WindowLookup};
use wyt_platform::{
    hostname_for, sample_with_watch, AddressBarSource, CloseOutcome, ProcessKiller, ProcessLister,
    WindowCloser, WindowEnumerator,
};

use crate::api::{ApiClient, ApiError};
use crate::skew::SkewClock;
use crate::transport::Transport;

/// The configuration is refreshed this often while it works...
pub const CONFIG_REFRESH_SECONDS: i64 = 300;
/// ...and this often while it does not.
pub const CONFIG_RETRY_SECONDS: i64 = 30;
/// A `Retry-After` is honored up to this long.
const MAX_RETRY_AFTER_SECONDS: i64 = 300;
/// `last_error` sent to the server is cut to this many characters.
const MAX_LAST_ERROR: usize = 300;
/// A pause between two iterations longer than `2 * sample_interval + RESUME_SLACK_SECONDS` of
/// wall-clock time means the machine slept (an iteration normally takes about a second, and a
/// request at most its timeout).
pub const RESUME_SLACK_SECONDS: i64 = 60;

/// Everything the loop needs from the operating system's desktop, as one object-safe trait.
/// Blanket-implemented for anything that provides the platform traits (`Win32*`, `FakeDesktop`).
pub trait Desktop {
    fn sample(&self, filter: &ProcessFilter) -> Result<Vec<Window>, String>;
    fn window_title(&self, id: u64) -> Option<String>;
    fn close_window(&self, id: u64, expected_title: &str) -> Result<CloseOutcome, String>;
    fn kill_window_owner(&self, id: u64) -> Result<(), String>;
    fn kill_pid(&self, pid: u32) -> Result<(), String>;
}

impl<T> Desktop for T
where
    T: WindowEnumerator + ProcessLister + WindowLookup + WindowCloser + ProcessKiller,
{
    fn sample(&self, filter: &ProcessFilter) -> Result<Vec<Window>, String> {
        let raw = WindowEnumerator::windows(self).map_err(|e| e.to_string())?;
        sample_with_watch(filter, &raw, self).map_err(|e| e.to_string())
    }

    fn window_title(&self, id: u64) -> Option<String> {
        WindowLookup::title(self, id)
    }

    fn close_window(&self, id: u64, expected_title: &str) -> Result<CloseOutcome, String> {
        WindowCloser::close(self, id, expected_title).map_err(|e| e.to_string())
    }

    fn kill_window_owner(&self, id: u64) -> Result<(), String> {
        ProcessKiller::kill_window_owner(self, id).map_err(|e| e.to_string())
    }

    fn kill_pid(&self, pid: u32) -> Result<(), String> {
        ProcessKiller::kill_pid(self, pid).map_err(|e| e.to_string())
    }
}

struct Lookup<'a>(&'a dyn Desktop);

impl WindowLookup for Lookup<'_> {
    fn title(&self, id: u64) -> Option<String> {
        self.0.window_title(id)
    }
}

/// Which Windows account is being tracked right now. `None` while nobody is logged on.
/// (The real implementation reads it from the session token; P3-8 replaces it with the helper
/// session mapping.)
pub trait AccountSource {
    fn account(&self) -> Option<AccountRef>;
}

impl AccountSource for Box<dyn AccountSource> {
    fn account(&self) -> Option<AccountRef> {
        (**self).account()
    }
}

/// Fixed answer, for tests and development.
#[derive(Debug, Clone)]
pub struct FixedAccount(pub Option<AccountRef>);

impl AccountSource for FixedAccount {
    fn account(&self) -> Option<AccountRef> {
        self.0.clone()
    }
}

/// The session helpers as the loop sees them (P3-8): the way dialogs reach the child's desktop.
/// Implemented by [`crate::hub::HelperHub`].
pub trait HelperUi {
    /// Accept new helpers and read their messages; called once per iteration.
    fn poll(&self);
    /// Hand a UI action (warning, time-up, close) to the helper of the Windows account `sid`.
    /// False if the action is not a UI action or that account has no helper.
    fn dispatch(&self, sid: &str, action: &Action) -> bool;
}

/// Waits between iterations. Returns `false` when the service must stop.
pub trait Sleeper {
    fn sleep(&self, seconds: u64) -> bool;
}

/// Sleeps on a channel: a message (or a dropped sender) means "stop now".
#[derive(Debug)]
pub struct ChannelSleeper(pub Receiver<()>);

impl Sleeper for ChannelSleeper {
    fn sleep(&self, seconds: u64) -> bool {
        matches!(
            self.0.recv_timeout(Duration::from_secs(seconds)),
            Err(RecvTimeoutError::Timeout)
        )
    }
}

pub struct Runner<'a, T: Transport, C: Clock + Clone, N: NonceSource> {
    api: ApiClient<T, SkewClock<C>, N>,
    clock: C,
    desktop: &'a dyn Desktop,
    bars: &'a dyn AddressBarSource,
    accounts: &'a dyn AccountSource,
    ui: Option<&'a dyn HelperUi>,
    /// SID of the account sampled last: the one the actions of this iteration belong to.
    current_sid: Option<String>,
    config: Config,
    enforcer: Enforcer<C>,
    next_sample_at: i64,
    next_config_at: i64,
    last_error: String,
    /// Wall-clock time of the previous iteration, to detect standby by the jump.
    last_step: i64,
    /// Set by the service control handler on a power-resume event.
    resume: Arc<AtomicBool>,
}

impl<T: Transport, C: Clock + Clone, N: NonceSource> std::fmt::Debug for Runner<'_, T, C, N> {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.debug_struct("Runner")
            .field("next_sample_at", &self.next_sample_at)
            .field("next_config_at", &self.next_config_at)
            .finish_non_exhaustive()
    }
}

impl<'a, T: Transport, C: Clock + Clone, N: NonceSource> Runner<'a, T, C, N> {
    pub fn new(
        api: ApiClient<T, SkewClock<C>, N>,
        clock: C,
        desktop: &'a dyn Desktop,
        bars: &'a dyn AddressBarSource,
        accounts: &'a dyn AccountSource,
    ) -> Self {
        let config = Config::default();
        let now = clock.now();
        Self {
            api,
            enforcer: Enforcer::new(clock.clone(), &config),
            clock,
            desktop,
            bars,
            accounts,
            ui: None,
            current_sid: None,
            config,
            next_sample_at: now,
            next_config_at: now,
            last_error: String::new(),
            last_step: now,
            resume: Arc::new(AtomicBool::new(false)),
        }
    }

    /// Use a flag shared with the power-event handler instead of the private one.
    #[must_use]
    pub fn with_resume_flag(mut self, flag: Arc<AtomicBool>) -> Self {
        self.resume = flag;
        self
    }

    /// Show dialogs (and close windows) through the session helpers.
    #[must_use]
    pub fn with_ui(mut self, ui: &'a dyn HelperUi) -> Self {
        self.ui = Some(ui);
        self
    }

    /// Flag that tells the loop the machine just resumed from standby. Share it with the
    /// power-event handler; the loop clears it.
    pub fn resume_flag(&self) -> Arc<AtomicBool> {
        Arc::clone(&self.resume)
    }

    pub fn config(&self) -> &Config {
        &self.config
    }

    pub fn api(&self) -> &ApiClient<T, SkewClock<C>, N> {
        &self.api
    }

    /// Run until the sleeper says stop.
    pub fn run(&mut self, sleeper: &dyn Sleeper) {
        loop {
            self.step();
            if !sleeper.sleep(1) {
                break;
            }
        }
    }

    /// One iteration: refresh the configuration and sample when due, then advance the doom
    /// timers. Returns the actions that were emitted (and already executed).
    pub fn step(&mut self) -> Vec<Action> {
        if let Some(ui) = self.ui {
            ui.poll();
        }
        let now = self.clock.now();
        self.detect_resume(now);
        if now >= self.next_config_at {
            self.refresh_config(now);
        }
        let mut actions = Vec::new();
        if now >= self.next_sample_at {
            self.next_sample_at = now + self.config.sample_interval_seconds.max(1);
            actions.extend(self.sample(now));
        }
        actions.extend(self.enforcer.tick(&Lookup(self.desktop)));
        self.execute(&actions);
        actions
    }

    /// Standby/hibernation handling (P3-6.5). Either the power event fired or the wall clock
    /// jumped. The offline measurement restarts from now, so the first requests after the wake-up
    /// (the network is usually not up yet) cannot doom anything, and the next sample is taken
    /// right away instead of waiting out the old schedule.
    fn detect_resume(&mut self, now: i64) {
        let gap = now - self.last_step;
        self.last_step = now;
        let limit = 2 * self.config.sample_interval_seconds.max(1) + RESUME_SLACK_SECONDS;
        let signalled = self.resume.swap(false, Ordering::SeqCst);
        if signalled || gap > limit {
            log::info!("resume from standby detected (signal: {signalled}, gap: {gap}s)");
            self.enforcer.on_resume();
            self.next_sample_at = now;
        }
    }

    fn refresh_config(&mut self, now: i64) {
        let Some(account) = self.accounts.account() else {
            self.next_config_at = now + CONFIG_RETRY_SECONDS;
            return;
        };
        match self.api.config(&account.sid) {
            Ok(resp) => {
                self.next_config_at = now + CONFIG_REFRESH_SECONDS;
                self.apply_config(&resp);
            }
            Err(e) => {
                // Keep the previous (or default) configuration; this is not an /rx failure.
                log::warn!("config fetch failed: {e}");
                self.next_config_at = now + CONFIG_RETRY_SECONDS;
            }
        }
    }

    fn apply_config(&mut self, resp: &ConfigResponse) {
        let (mut fresh, errors) = Config::from_server(resp);
        fresh.disable_enforcement = self.config.disable_enforcement;
        for msg in errors {
            log::warn!("{msg}");
        }
        let timing_changed = (
            fresh.grace_period_seconds,
            fresh.kill_after_seconds,
            fresh.offline_grace_period_seconds,
            fresh.warn_seconds,
        ) != (
            self.config.grace_period_seconds,
            self.config.kill_after_seconds,
            self.config.offline_grace_period_seconds,
            self.config.warn_seconds,
        );
        let interval_changed = fresh.sample_interval_seconds != self.config.sample_interval_seconds;
        self.config = fresh;
        if timing_changed {
            // The state machine bakes these in; rebuilding it drops pending doom timers, which
            // restart with the next sample. Settings change rarely, so this is acceptable.
            log::info!("timing settings changed, restarting the enforcement state");
            self.enforcer = Enforcer::new(self.clock.clone(), &self.config);
        }
        if interval_changed {
            log::info!(
                "sample interval is now {}s",
                self.config.sample_interval_seconds
            );
        }
    }

    fn sample(&mut self, now: i64) -> Vec<Action> {
        let Some(account) = self.accounts.account() else {
            log::debug!("no interactive account, skipping sample");
            return Vec::new();
        };
        self.current_sid = Some(account.sid.clone());
        let windows = match self.desktop.sample(&self.config.filter) {
            Ok(w) => w,
            Err(e) => {
                log::warn!("enumerating windows failed: {e}");
                return Vec::new();
            }
        };
        let request = self.build_request(account, &windows);
        let outcome = self
            .api
            .rx(&request)
            .and_then(|resp| check_shape(&request, resp));
        match outcome {
            Ok(resp) => {
                self.last_error.clear();
                let limits = to_limit_statuses(&resp, &windows);
                self.enforcer.on_sample(&windows, &limits)
            }
            Err(e) => self.on_rx_failure(&e, &windows, now),
        }
    }

    fn build_request(&self, account: AccountRef, windows: &[Window]) -> RxRequest {
        RxRequest {
            account,
            last_error: self.last_error.clone(),
            windows: windows
                .iter()
                .map(|w| RxWindow {
                    title: w.title.clone(),
                    hostname: w
                        .ids
                        .first()
                        .and_then(|&id| hostname_for(id, &w.title, &w.process, self.bars)),
                    process: w.process.clone(),
                })
                .collect(),
        }
    }

    fn on_rx_failure(&mut self, e: &ApiError, windows: &[Window], now: i64) -> Vec<Action> {
        log::warn!("rx failed: {e}");
        self.last_error = one_line(&e.to_string());
        if let ApiError::Rejected {
            retry_after_seconds: Some(secs),
            ..
        } = e
        {
            let secs = i64::try_from(*secs)
                .unwrap_or(i64::MAX)
                .min(MAX_RETRY_AFTER_SECONDS);
            self.next_sample_at = self.next_sample_at.max(now + secs);
        }
        self.enforcer.on_failure(windows)
    }

    /// True if the helper of the current account took the action.
    fn to_helper(&self, action: &Action) -> bool {
        match (self.ui, &self.current_sid) {
            (Some(ui), Some(sid)) => ui.dispatch(sid, action),
            _ => false,
        }
    }

    fn execute(&self, actions: &[Action]) {
        for a in actions {
            let by_helper = self.to_helper(a);
            match a {
                Action::Close { id, title } if by_helper => {
                    log::info!("asked the helper to close '{title}' ({id})");
                }
                Action::Close { id, title } => match self.desktop.close_window(*id, title) {
                    Ok(outcome) => log::info!("close '{title}' ({id}): {outcome:?}"),
                    Err(e) => log::warn!("close '{title}' ({id}) failed: {e}"),
                },
                Action::Kill { id } => match self.desktop.kill_window_owner(*id) {
                    Ok(()) => log::info!("killed owner of window {id}"),
                    Err(e) => log::warn!("kill owner of window {id} failed: {e}"),
                },
                Action::KillProcess { pid } => match self.desktop.kill_pid(*pid) {
                    Ok(()) => log::info!("killed process {pid}"),
                    Err(e) => log::warn!("kill process {pid} failed: {e}"),
                },
                // The dialogs are shown by the session helper (P3-8/P3-9); without one they are
                // only logged.
                Action::Warn(rows) => log::info!("time low: {} window(s)", rows.len()),
                Action::AskClose(rows) => log::info!("time up: {} window(s)", rows.len()),
                Action::OfflineNotice => {
                    log::warn!("server is unreachable, windows will be closed");
                }
                Action::Skipped(msg) => log::info!("{msg}"),
            }
        }
    }
}

/// `windows` in the answer must match the request one to one (spec section 4.3).
fn check_shape(req: &RxRequest, resp: RxResponse) -> Result<RxResponse, ApiError> {
    if resp.windows.len() == req.windows.len() {
        Ok(resp)
    } else {
        Err(ApiError::Malformed(format!(
            "rx answered {} window entries for {} windows",
            resp.windows.len(),
            req.windows.len()
        )))
    }
}

fn slot_text(slot: Option<&Slot>) -> String {
    slot.map(|s| format!("{}-{}", s.from, s.to))
        .unwrap_or_default()
}

/// Turn the answer into the core's input: each limit with the titles of the sampled windows
/// that count against it (matched by index).
pub fn to_limit_statuses(resp: &RxResponse, windows: &[Window]) -> Vec<LimitStatus> {
    resp.limits
        .iter()
        .map(|l| LimitStatus {
            id: l.id,
            locked: l.locked,
            remaining: l.remaining_seconds,
            total: l.total_seconds,
            current_slot: slot_text(l.current_slot.as_ref()),
            next_slot: slot_text(l.next_slot.as_ref()),
            name: l.name.clone(),
            titles: resp
                .windows
                .iter()
                .zip(windows)
                .filter(|(wl, _)| wl.limit_ids.contains(&l.id))
                .map(|(_, w)| w.title.clone())
                .collect(),
        })
        .collect()
}

/// Single line for `last_error` (legacy: runs of CR/LF become ` // `), length capped.
fn one_line(s: &str) -> String {
    let mut out = String::new();
    let mut in_break = false;
    for c in s.chars() {
        if c == '\r' || c == '\n' {
            if !in_break {
                out.push_str(" // ");
            }
            in_break = true;
        } else {
            in_break = false;
            out.push(c);
        }
    }
    out.chars().take(MAX_LAST_ERROR).collect()
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn one_line_collapses_line_breaks_and_caps_length() {
        assert_eq!(one_line("a\r\n\nb"), "a // b");
        assert_eq!(one_line(&"x".repeat(1000)).len(), MAX_LAST_ERROR);
    }
}
