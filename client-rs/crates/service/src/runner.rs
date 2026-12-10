//! Th main loop (P3-6.2, P3-6.4): sample the desktop, post `/v1/rx`, apply the answer to the
//! enforcement state machine and execute the resulting actions.
//!
//! All I/O is behind traits ([`Transport`], [`Desktop`], [`AccountSource`], [`Sleeper`], the
//! clock), so the whole loop runs on any platform with fakes. [`Runner::step`] is one iteration
//! of about one second: it samples when due and always advances the doom timers.

use std::collections::BTreeMap;
use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::mpsc::{Receiver, RecvTimeoutError};
use std::sync::Arc;
use std::time::Duration;

use wyt_core::protocol::{
    AccountRef, AccountStatus, ConfigResponse, RxRequest, RxResponse, RxWindow, Slot,
};
use wyt_core::signing::NonceSource;
use wyt_core::{
    Access, Action, CachedLimit, Clock, Config, Enforcer, LimitCache, LimitStatus, Policy,
    ProcessFilter, RawWindow, SessionEnd, Verdict, Window, WindowLookup,
};
use wyt_platform::{
    host_from_url_text, hostname_for, path_from_url_text, sample_with_watch, AddressBarSource,
    CloseOutcome, ProcessKiller, ProcessLister, WindowCloser, WindowEnumerator,
};

use crate::api::{ApiClient, ApiError};
use crate::queue::{BlobStore, OfflineQueue, QueuedSample};
use crate::skew::SkewClock;
use crate::transport::Transport;

/// The configuration is refreshed this often while it works...
pub const CONFIG_REFRESH_SECONDS: i64 = 300;
/// ...and this often while it does not.
pub const CONFIG_RETRY_SECONDS: i64 = 30;
/// Between two reports the windows are checked against the block lists this often (locally, nothing
/// is sent), so a blocked site does not wait for the next report.
pub const BLOCK_CHECK_SECONDS: i64 = 3;
/// A `Retry-After` is honored up to this long.
const MAX_RETRY_AFTER_SECONDS: i64 = 300;
/// `last_error` sent to the server is cut to this many characters.
const MAX_LAST_ERROR: usize = 300;
/// A pause between two iterations longer than `2 * sample_interval + RESUME_SLACK_SECONDS` of
/// wall-clock time means the machine slept (an iteration normally takes about a second, and a
/// request at most its timeout).
pub const RESUME_SLACK_SECONDS: i64 = 60;
/// While online the limit cache is written at most this often (offline: on every sample).
const CACHE_SAVE_INTERVAL_SECONDS: i64 = 60;
/// Most batches sent in one iteration while catching up.
const MAX_BATCHES_PER_STEP: usize = 16;

/// Everything the loop needs from the operating system's desktop, as one object-safe trait.
/// Blanket-implemented for anything that provides the platform traits (`Win32*`, `FakeDesktop`).
pub trait Desktop {
    /// The windows of the Terminal-services `sessions` (empty: all), filtered and grouped.
    fn sample(&self, filter: &ProcessFilter, sessions: &[u32]) -> Result<Vec<Window>, String>;
    /// Group and filter windows that were enumerated elsewhere (by a session helper), adding the
    /// watched processes of `sessions` that have no window (CB-029).
    fn sample_from(
        &self,
        raw: Vec<RawWindow>,
        filter: &ProcessFilter,
        sessions: &[u32],
    ) -> Result<Vec<Window>, String>;
    fn window_title(&self, id: u64) -> Option<String>;
    fn close_window(&self, id: u64, expected_title: &str) -> Result<CloseOutcome, String>;
    fn kill_window_owner(&self, id: u64) -> Result<(), String>;
    fn kill_pid(&self, pid: u32) -> Result<(), String>;
}

impl<T> Desktop for T
where
    T: WindowEnumerator + ProcessLister + WindowLookup + WindowCloser + ProcessKiller,
{
    fn sample(&self, filter: &ProcessFilter, sessions: &[u32]) -> Result<Vec<Window>, String> {
        let raw =
            WindowEnumerator::windows_in_sessions(self, sessions).map_err(|e| e.to_string())?;
        sample_with_watch(filter, &raw, self, sessions).map_err(|e| e.to_string())
    }

    fn sample_from(
        &self,
        raw: Vec<RawWindow>,
        filter: &ProcessFilter,
        sessions: &[u32],
    ) -> Result<Vec<Window>, String> {
        sample_with_watch(filter, &raw, self, sessions).map_err(|e| e.to_string())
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

/// Titles for the doom timers: from the helpers' last listing when they list the windows (service
/// mode), else from the desktop itself.
struct Lookup<'a>(&'a dyn Desktop, Option<&'a dyn HelperUi>);

impl WindowLookup for Lookup<'_> {
    fn title(&self, id: u64) -> Option<String> {
        match self.1.filter(|ui| ui.lists_windows()) {
            Some(ui) => ui.window_title(id),
            None => self.0.window_title(id),
        }
    }
}

/// One Windows account that has a logged-on session on this PC right now (CB-310 series).
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct ActiveAccount {
    /// SID and display name; the SID is the one Windows reports, never a helper's claim.
    pub account: AccountRef,
    /// The Terminal-services sessions the account is logged on in (console, fast user switching,
    /// RDP). Its windows are the ones that run in these sessions; empty means "all windows"
    /// (development and `--console` only).
    pub sessions: Vec<u32>,
    /// A display is attached to at least one of the sessions. A disconnected account keeps being
    /// tracked only while its windows exist (CB-312).
    pub connected: bool,
}

impl ActiveAccount {
    /// An account with a display and no session restriction.
    pub fn new(account: AccountRef) -> Self {
        Self {
            account,
            sessions: Vec::new(),
            connected: true,
        }
    }
}

/// The Windows accounts being tracked right now: every interactive account with a logged-on
/// session, in any order, at most once per SID. Empty while nobody is logged on. (The real
/// implementation reads them from the verified helper connections, P3-8; `--console` mode uses
/// the account of the process itself.)
pub trait AccountSource {
    fn accounts(&self) -> Vec<ActiveAccount>;
}

impl AccountSource for Box<dyn AccountSource> {
    fn accounts(&self) -> Vec<ActiveAccount> {
        (**self).accounts()
    }
}

/// Fixed answer, for tests and development.
#[derive(Debug, Clone)]
pub struct FixedAccount(pub Option<AccountRef>);

impl AccountSource for FixedAccount {
    fn accounts(&self) -> Vec<ActiveAccount> {
        self.0.iter().cloned().map(ActiveAccount::new).collect()
    }
}

/// A list of accounts that can change while the loop runs (logon, logoff), for tests and the
/// development client. Clones share the list.
#[derive(Debug, Clone, Default)]
pub struct SharedAccounts(Arc<std::sync::Mutex<Vec<ActiveAccount>>>);

impl SharedAccounts {
    pub fn set(&self, accounts: Vec<ActiveAccount>) {
        *self
            .0
            .lock()
            .unwrap_or_else(std::sync::PoisonError::into_inner) = accounts;
    }
}

impl AccountSource for SharedAccounts {
    fn accounts(&self) -> Vec<ActiveAccount> {
        self.0
            .lock()
            .unwrap_or_else(std::sync::PoisonError::into_inner)
            .clone()
    }
}

/// The session helpers as the loop sees them (P3-8): the way dialogs reach the child's desktop.
/// Implemented by [`crate::hub::HelperHub`].
pub trait HelperUi {
    /// Accept new helpers and read their messages; called once per iteration.
    fn poll(&self);
    /// Hand a UI action (warning, time-up, close) to the helper of the Windows account `sid`
    /// and to no other account's helper (CB-311). False if the action is not a UI action or
    /// that account has no helper.
    fn dispatch(&self, sid: &str, action: &Action) -> bool;
    /// The service runs with `disable_enforcement` (P3-9.5): helpers show error windows only
    /// then. Called at startup; helpers that connect later are told by the hub.
    fn set_show_errors(&self, _enabled: bool) {}
    /// Accounts whose child pressed "ask for more time" since the last call (verified accounts,
    /// each at most once).
    fn take_time_requests(&self) -> Vec<AccountRef> {
        Vec::new()
    }
    /// The address-bar text of a browser window as its helper read it (the service cannot: the
    /// window is in another session).
    fn window_url(&self, _id: u64) -> Option<String> {
        None
    }
    /// The title a window had in the last listing of its helper: the check "is the window still
    /// there, and is it still that one" that the service cannot make itself.
    fn window_title(&self, _id: u64) -> Option<String> {
        None
    }
    /// Show a message to the child of `sid`; false when it has no helper.
    fn notify(&self, _sid: &str, _text: &str) -> bool {
        false
    }
    /// The helpers enumerate the windows (the service itself runs in session 0 and cannot see a
    /// user's desktop). When false, the loop enumerates through the [`Desktop`] (development,
    /// `--console`, tests).
    fn lists_windows(&self) -> bool {
        false
    }
    /// The windows of the Windows account `sid`, listed by its helper(s) in their own sessions.
    fn enumerate_windows(&self, _sid: &str) -> Result<Vec<RawWindow>, EnumError> {
        Err(EnumError::NoHelper)
    }
}

/// Why the windows of an account could not be listed.
#[derive(Debug, Clone, PartialEq, Eq)]
pub enum EnumError {
    /// The account has no helper (not started yet, died, session gone): nothing to enforce.
    NoHelper,
    /// A helper did not answer in time, died mid-request or reported an error.
    Failed(String),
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

/// Everything that belongs to one Windows account (CB-310): its settings, its enforcement
/// state machine, what the server last said about it. Nothing here is shared with another
/// account, so accounts can never use up or hold each other's limits.
struct AccountState<C: Clock + Clone> {
    account: AccountRef,
    sessions: Vec<u32>,
    connected: bool,
    /// Settings as the server serves them for this account (a child may have overrides).
    config: Config,
    enforcer: Enforcer<C>,
    /// Mapping state from the last answer of the server (`/v1/config` or `/v1/rx`).
    status: Option<AccountStatus>,
    /// Daily allowance of an `unassigned` account, in seconds (`/v1/config`).
    default_daily: Option<i64>,
    next_config_at: i64,
    /// Version of the configuration in use; the server repeats the current one with every report.
    settings_version: Option<String>,
    /// `last_error` sent in this account's next request.
    last_error: String,
    /// The server has answered a `/v1/rx` for this account since the service started.
    reported: bool,
    /// Block and allow lists of this account (`access` in `/v1/config`).
    access: Access,
}

pub struct Runner<'a, T: Transport, C: Clock + Clone, N: NonceSource> {
    api: ApiClient<T, SkewClock<C>, N>,
    clock: C,
    desktop: &'a dyn Desktop,
    bars: &'a dyn AddressBarSource,
    accounts: &'a dyn AccountSource,
    ui: Option<&'a dyn HelperUi>,
    /// Takes the update offers of the server; none: this client does not update itself.
    updates: Option<&'a dyn crate::update::UpdateSink>,
    /// What the site filter (the proxy) needs to know: the rules and the sessions of each account.
    filter: Option<std::sync::Arc<crate::filter::FilterState>>,
    /// Defaults for accounts the server has not answered for yet, plus the local
    /// `disable_enforcement` switch.
    base_config: Config,
    /// One entry per logged-on account (CB-310).
    states: BTreeMap<String, AccountState<C>>,
    /// Accounts whose missing or failed helper was already logged (cleared on the next success).
    enum_warned: std::collections::BTreeSet<String>,
    /// Browser sites already logged with their verdict, so the journal shows each once (diagnosis
    /// of "a site is not recognised or not blocked"); capped.
    sites_logged: std::cell::RefCell<std::collections::BTreeSet<String>>,
    next_sample_at: i64,
    next_block_check_at: i64,
    /// `last_error` of the offline queue batches.
    last_error: String,
    /// Wall-clock time of the previous iteration, to detect standby by the jump.
    last_step: i64,
    /// Set by the service control handler on a power-resume event.
    resume: Arc<AtomicBool>,
    /// Samples that could not be sent, flushed in order after the next success (P3-10.1/2).
    queue: Option<OfflineQueue>,
    /// What the server last said about limits and titles, for enforcing offline (P3-10.3).
    cache: LimitCache,
    cache_store: Option<Box<dyn BlobStore>>,
    cache_saved_at: i64,
    /// Offset of local time from UTC in seconds at the given Unix time, for the day boundary of
    /// the default allowance (CB-301).
    local_offset: fn(i64) -> i64,
}

impl<T: Transport, C: Clock + Clone, N: NonceSource> std::fmt::Debug for Runner<'_, T, C, N> {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.debug_struct("Runner")
            .field("next_sample_at", &self.next_sample_at)
            .field("accounts", &self.states.keys().collect::<Vec<_>>())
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
        let now = clock.now();
        Self {
            api,
            clock,
            desktop,
            bars,
            accounts,
            ui: None,
            updates: None,
            filter: None,
            base_config: Config::default(),
            states: BTreeMap::new(),
            enum_warned: std::collections::BTreeSet::new(),
            sites_logged: std::cell::RefCell::new(std::collections::BTreeSet::new()),
            next_sample_at: now,
            next_block_check_at: now,
            last_error: String::new(),
            last_step: now,
            resume: Arc::new(AtomicBool::new(false)),
            queue: None,
            cache: LimitCache::default(),
            cache_store: None,
            cache_saved_at: 0,
            local_offset: |_| 0,
        }
    }

    /// Use a flag shared with the power-event handler instead of the private one.
    #[must_use]
    pub fn with_resume_flag(mut self, flag: Arc<AtomicBool>) -> Self {
        self.resume = flag;
        self
    }

    /// How local time differs from UTC at a given Unix time (default: not at all). Decides when
    /// the day of the default allowance of an unassigned account ends (CB-301).
    #[must_use]
    pub fn with_local_offset(mut self, offset: fn(i64) -> i64) -> Self {
        self.local_offset = offset;
        self
    }

    /// Queue unsent samples and keep enforcing from the cache while the server is unreachable
    /// (P3-10). The cache is loaded from `cache_store`; an unreadable one is logged and ignored.
    #[must_use]
    pub fn with_offline(mut self, queue: OfflineQueue, cache_store: Box<dyn BlobStore>) -> Self {
        match cache_store.load() {
            Ok(Some(bytes)) => match serde_json::from_slice(&bytes) {
                Ok(c) => self.cache = c,
                Err(e) => log::warn!("limit cache is corrupt, ignoring it: {e}"),
            },
            Ok(None) => {}
            Err(e) => log::warn!("limit cache unreadable, ignoring it: {e}"),
        }
        self.queue = Some(queue);
        self.cache_store = Some(cache_store);
        self
    }

    /// The offline feature (queue and cache) is configured; without it the plain offline rule
    /// of CB-102 applies.
    fn offline_enabled(&self) -> bool {
        self.cache_store.is_some()
    }

    /// Samples waiting for the server.
    pub fn queued_samples(&self) -> usize {
        self.queue.as_ref().map_or(0, OfflineQueue::len)
    }

    /// Write the cache now (the loop writes it at most once a minute while online).
    pub fn flush_state(&mut self) {
        self.persist_cache(self.clock.now(), true);
    }

    fn persist_cache(&mut self, now: i64, force: bool) {
        let Some(store) = &self.cache_store else {
            return;
        };
        if !force && now - self.cache_saved_at < CACHE_SAVE_INTERVAL_SECONDS {
            return;
        }
        self.cache_saved_at = now;
        match serde_json::to_vec(&self.cache) {
            Ok(bytes) => {
                if let Err(e) = store.save(&bytes) {
                    log::warn!("cannot save the limit cache: {e}");
                }
            }
            Err(e) => log::warn!("cannot serialize the limit cache: {e}"),
        }
    }

    /// Show dialogs (and close windows) through the session helpers.
    #[must_use]
    pub fn with_ui(mut self, ui: &'a dyn HelperUi) -> Self {
        self.ui = Some(ui);
        self
    }

    /// Install the updates a parent approves (see [`crate::update`]).
    #[must_use]
    pub fn with_updates(mut self, updates: &'a dyn crate::update::UpdateSink) -> Self {
        self.updates = Some(updates);
        self
    }

    /// Tell the site filter about the accounts: their sessions (so it knows whose connection it
    /// is) and their block and allow lists.
    #[must_use]
    pub fn with_filter(mut self, filter: std::sync::Arc<crate::filter::FilterState>) -> Self {
        filter.set_enabled(!self.base_config.disable_enforcement);
        self.filter = Some(filter);
        self
    }

    /// Debug mode from `service.toml` (CB-014): nothing is closed or killed, the would-be actions
    /// are reported instead. A local setting: the v1 config has no such key, and the server must
    /// not be able to switch enforcement off.
    pub fn with_disable_enforcement(mut self, disabled: bool) -> Self {
        self.base_config.disable_enforcement = disabled;
        if let Some(filter) = &self.filter {
            filter.set_enabled(!disabled);
        }
        if let Some(ui) = self.ui {
            ui.set_show_errors(disabled);
        }
        self
    }

    /// Flag that tells the loop the machine just resumed from standby. Share it with the
    /// power-event handler; the loop clears it.
    pub fn resume_flag(&self) -> Arc<AtomicBool> {
        Arc::clone(&self.resume)
    }

    /// The settings of the first tracked account (by SID), or the defaults while there is none.
    pub fn config(&self) -> &Config {
        self.states
            .values()
            .next()
            .map_or(&self.base_config, |s| &s.config)
    }

    /// SIDs of the accounts tracked right now (ascending).
    pub fn tracked_sids(&self) -> Vec<String> {
        self.states.keys().cloned().collect()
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
        self.flush_state();
    }

    /// One iteration (see [`Self::step_by_account`]); the actions of all accounts together.
    pub fn step(&mut self) -> Vec<Action> {
        self.step_by_account()
            .into_iter()
            .flat_map(|(_, actions)| actions)
            .collect()
    }

    /// One iteration: follow logons and logoffs, refresh the settings of the accounts that are
    /// due, sample every account when due, then advance every account's doom timers. Returns the
    /// actions that were emitted (and already executed) with the SID they belong to.
    pub fn step_by_account(&mut self) -> Vec<(String, Vec<Action>)> {
        if let Some(ui) = self.ui {
            ui.poll();
            self.send_time_requests(ui);
        }
        let now = self.clock.now();
        self.detect_resume(now);
        self.sync_accounts(now);
        let due: Vec<String> = self
            .states
            .iter()
            .filter(|(_, s)| now >= s.next_config_at)
            .map(|(sid, _)| sid.clone())
            .collect();
        for sid in due {
            self.refresh_config(&sid, now);
        }
        let mut out: BTreeMap<String, Vec<Action>> = BTreeMap::new();
        if now >= self.next_sample_at {
            self.next_sample_at = now + self.sample_interval();
            self.next_block_check_at = now + BLOCK_CHECK_SECONDS;
            for (sid, actions) in self.sample_round(now) {
                out.entry(sid).or_default().extend(actions);
            }
        } else if now >= self.next_block_check_at {
            // Not a report, only a look at the windows for blocked sites and programs.
            self.next_block_check_at = now + BLOCK_CHECK_SECONDS;
            for (sid, actions) in self.block_check() {
                out.entry(sid).or_default().extend(actions);
            }
        }
        let desktop = self.desktop;
        let ui = self.ui;
        for (sid, st) in &mut self.states {
            let ticked = st.enforcer.tick(&Lookup(desktop, ui));
            out.entry(sid.clone()).or_default().extend(ticked);
        }
        let out: Vec<_> = out.into_iter().filter(|(_, a)| !a.is_empty()).collect();
        for (sid, actions) in &out {
            self.execute(sid, actions);
        }
        out
    }

    /// Seconds between two samples: the shortest interval any account's settings ask for.
    fn sample_interval(&self) -> i64 {
        self.states
            .values()
            .map(|s| s.config.sample_interval_seconds)
            .min()
            .unwrap_or(self.base_config.sample_interval_seconds)
            .max(1)
    }

    fn new_state(&self, active: &ActiveAccount, now: i64) -> AccountState<C> {
        AccountState {
            account: active.account.clone(),
            sessions: active.sessions.clone(),
            connected: active.connected,
            config: self.base_config.clone(),
            enforcer: Enforcer::new(self.clock.clone(), &self.base_config),
            status: None,
            default_daily: None,
            next_config_at: now,
            settings_version: None,
            last_error: String::new(),
            reported: false,
            access: Access::default(),
        }
    }

    /// Accounts appear and disappear with logon and logoff (CB-313).
    fn sync_accounts(&mut self, now: i64) {
        let active = self.accounts.accounts();
        let gone: Vec<String> = self
            .states
            .keys()
            .filter(|sid| !active.iter().any(|a| &a.account.sid == *sid))
            .cloned()
            .collect();
        for sid in gone {
            log::info!("account {sid} is no longer logged on, tracking stopped");
            self.states.remove(&sid);
        }
        for a in active {
            match self.states.get_mut(&a.account.sid) {
                Some(st) => {
                    st.account = a.account;
                    st.sessions = a.sessions;
                    st.connected = a.connected;
                }
                None => {
                    log::info!(
                        "account {} ({}) is now tracked",
                        a.account.name,
                        a.account.sid
                    );
                    let st = self.new_state(&a, now);
                    self.states.insert(a.account.sid.clone(), st);
                }
            }
        }
        if let Some(filter) = &self.filter {
            filter.set_sessions(
                self.states
                    .iter()
                    .flat_map(|(sid, st)| st.sessions.iter().map(move |s| (*s, sid.clone())))
                    .collect(),
            );
        }
    }

    /// Standby/hibernation handling (P3-6.5). Either the power event fired or the wall clock
    /// jumped. The offline measurement restarts from now, so the first requests after the wake-up
    /// (the network is usually not up yet) cannot doom anything, and the next sample is taken
    /// right away instead of waiting out the old schedule.
    fn detect_resume(&mut self, now: i64) {
        let gap = now - self.last_step;
        self.last_step = now;
        let limit = 2 * self.sample_interval() + RESUME_SLACK_SECONDS;
        let signalled = self.resume.swap(false, Ordering::SeqCst);
        if signalled || gap > limit {
            log::info!("resume from standby detected (signal: {signalled}, gap: {gap}s)");
            for st in self.states.values_mut() {
                st.enforcer.on_resume();
            }
            self.next_sample_at = now;
        }
    }

    /// Pass on the children's "ask for more time" to the server and tell them what happened.
    fn send_time_requests(&mut self, ui: &dyn HelperUi) {
        for account in ui.take_time_requests() {
            let text = match self.api.time_request(&account) {
                Ok(status) => time_request_text(&status),
                Err(e) => {
                    log::warn!("time request of {} failed: {e}", account.sid);
                    "Your request could not be sent right now. Please ask your parent.".to_owned()
                }
            };
            ui.notify(&account.sid, &text);
        }
    }

    fn refresh_config(&mut self, sid: &str, now: i64) {
        match self.api.config(sid) {
            Ok(resp) => {
                if let (Some(updates), Some(offer)) = (self.updates, &resp.update) {
                    updates.offer(offer, now);
                }
                self.cache.record_status(now, sid, resp.account.status);
                let Some(st) = self.states.get_mut(sid) else {
                    return;
                };
                st.next_config_at = now + CONFIG_REFRESH_SECONDS;
                st.status = Some(resp.account.status);
                st.default_daily = resp
                    .account
                    .default_limit
                    .map(|d| d.daily_seconds)
                    .filter(|_| resp.account.status == AccountStatus::Unassigned);
                self.apply_config(sid, &resp);
            }
            Err(e) => {
                // Keep the previous (or default) configuration; this is not an /rx failure.
                log::warn!("config fetch for {sid} failed: {e}");
                if let Some(st) = self.states.get_mut(sid) {
                    st.next_config_at = now + CONFIG_RETRY_SECONDS;
                }
            }
        }
    }

    fn apply_config(&mut self, sid: &str, resp: &ConfigResponse) {
        // The first configuration of an account is always logged, even without rules, so the log
        // shows that the rules (or their absence) reached the client.
        let first_config = self
            .sites_logged
            .borrow_mut()
            .insert(format!("access|{sid}"));
        let disable = self.base_config.disable_enforcement;
        let clock = self.clock.clone();
        let Some(st) = self.states.get_mut(sid) else {
            return;
        };
        let (mut fresh, errors) = Config::from_server(resp);
        fresh.disable_enforcement = disable;
        for msg in errors {
            log::warn!("{msg}");
        }
        let timing_changed = (
            fresh.grace_period_seconds,
            fresh.kill_after_seconds,
            fresh.offline_grace_period_seconds,
            fresh.warn_seconds,
        ) != (
            st.config.grace_period_seconds,
            st.config.kill_after_seconds,
            st.config.offline_grace_period_seconds,
            st.config.warn_seconds,
        );
        let interval_changed = fresh.sample_interval_seconds != st.config.sample_interval_seconds;
        st.config = fresh;
        st.settings_version.clone_from(&resp.settings_version);
        if first_config || st.access != resp.access {
            let a = &resp.access;
            log::info!(
                "access rules of {sid}: block sites {:?}, allow sites {:?}, block programs {:?}, \
                 allow programs {:?}, only allowed sites {}, only allowed programs {}",
                a.block_sites,
                a.allow_sites,
                a.block_apps,
                a.allow_apps,
                a.only_allowed_sites,
                a.only_allowed_apps
            );
        }
        st.access = resp.access.clone();
        if let Some(filter) = &self.filter {
            filter.set_access(sid, resp.access.clone());
        }
        if let Some(until) = resp.access.expires_at {
            // Fetch again when the first temporary exception ends, so it stops on time.
            st.next_config_at = st.next_config_at.min(until + 1);
        }
        let policy = Policy {
            time_up: resp.enforcement.time_up,
            on_return: resp.enforcement.on_return,
            total_limit_id: resp.enforcement.total_limit_id,
        };
        if first_config || st.enforcer.policy() != policy {
            log::info!(
                "end of time for {sid}: time up {:?}, signing in again {:?}, total limit {:?}",
                policy.time_up,
                policy.on_return,
                policy.total_limit_id
            );
        }
        if timing_changed {
            // The state machine bakes these in; rebuilding it drops pending doom timers, which
            // restart with the next sample. Settings change rarely, so this is acceptable.
            log::info!("timing settings of {sid} changed, restarting its enforcement state");
            st.enforcer = Enforcer::new(clock, &st.config);
        }
        st.enforcer.set_policy(policy);
        if interval_changed {
            log::info!(
                "sample interval of {sid} is now {}s",
                st.config.sample_interval_seconds
            );
        }
    }

    /// One `/v1/rx` per tracked account (CB-310). A failure of the server ends the round for the
    /// accounts that are left: each of them would only wait out the same timeout.
    fn sample_round(&mut self, now: i64) -> Vec<(String, Vec<Action>)> {
        let sids: Vec<String> = self.states.keys().cloned().collect();
        let mut round_error: Option<ApiError> = None;
        let mut flushed = false;
        let mut out = Vec::new();
        for sid in sids {
            let actions = self.sample_account(&sid, now, &mut flushed, &mut round_error);
            out.push((sid, actions));
        }
        out
    }

    /// The filtered windows of an account as they are right now, from its helper (service mode)
    /// or from the desktop. `None` when they cannot be listed: logged once per outage, nothing to
    /// enforce.
    fn list_windows(&mut self, sid: &str) -> Option<Vec<Window>> {
        let st = self.states.get(sid)?;
        let sampled = match self.ui.filter(|ui| ui.lists_windows()) {
            // Service mode: the windows are in the child's session, which only that session's
            // helper can see. No helper, no windows, nothing to enforce (logged once per outage).
            Some(ui) => match ui.enumerate_windows(sid) {
                Ok(raw) => {
                    self.enum_warned.remove(sid);
                    self.desktop
                        .sample_from(raw, &st.config.filter, &st.sessions)
                }
                Err(e) => {
                    if self.enum_warned.insert(sid.to_owned()) {
                        match e {
                            EnumError::NoHelper => log::warn!(
                                "no helper for {sid}: its windows cannot be seen, nothing to enforce"
                            ),
                            EnumError::Failed(why) => log::warn!(
                                "the helper of {sid} could not list its windows, nothing to enforce: {why}"
                            ),
                        }
                    }
                    return None;
                }
            },
            None => self.desktop.sample(&st.config.filter, &st.sessions),
        };
        match sampled {
            Ok(w) => Some(w),
            Err(e) => {
                log::warn!("enumerating windows of {sid} failed: {e}");
                None
            }
        }
    }

    /// Between two reports: the windows are looked at again and those of blocked sites and
    /// programs are doomed, so a block does not wait for the next report. Nothing is sent to the
    /// server. Only accounts with lists are looked at (listing windows and reading the address
    /// bars is not free).
    fn block_check(&mut self) -> Vec<(String, Vec<Action>)> {
        let sids: Vec<String> = self
            .states
            .iter()
            .filter(|(_, st)| !st.access.is_empty() && st.status != Some(AccountStatus::Untracked))
            .map(|(sid, _)| sid.clone())
            .collect();
        let mut out = Vec::new();
        for sid in sids {
            let Some(windows) = self.list_windows(&sid) else {
                continue;
            };
            let Some(st) = self.states.get(&sid) else {
                continue;
            };
            let (_, _, blocked) = self.split_by_access(&st.access, windows);
            if blocked.is_empty() {
                continue;
            }
            if let Some(st) = self.states.get_mut(&sid) {
                let actions = st.enforcer.block(&blocked);
                if !actions.is_empty() {
                    log::info!(
                        "block check of {sid}: {} window(s) of blocked sites or programs",
                        blocked.len()
                    );
                    out.push((sid, actions));
                }
            }
        }
        out
    }

    fn sample_account(
        &mut self,
        sid: &str,
        now: i64,
        flushed: &mut bool,
        round_error: &mut Option<ApiError>,
    ) -> Vec<Action> {
        let Some(st) = self.states.get(sid) else {
            return Vec::new();
        };
        let status = st.status.or_else(|| self.cache.status(sid, now));
        // Not tracked: reported once so the server knows the account, never sampled again
        // (CB-304). A parent's later decision arrives with the next config refresh.
        if status == Some(AccountStatus::Untracked) && st.reported {
            return Vec::new();
        }
        let Some(windows) = self.list_windows(sid) else {
            return Vec::new();
        };
        let Some(st) = self.states.get(sid) else {
            return Vec::new();
        };
        // Block and allow lists: blocked windows are closed after a short grace and not reported
        // as usage; allowed windows are reported but never enforced.
        let (windows, enforce, blocked) = self.split_by_access(&st.access, windows);
        // A disconnected account is followed only while it has windows (CB-312).
        if !st.connected && st.reported && windows.is_empty() && blocked.is_empty() {
            return Vec::new();
        }
        let blocked_actions = match self.states.get_mut(sid) {
            Some(st) => st.enforcer.block(&blocked),
            None => Vec::new(),
        };
        let Some(st) = self.states.get(sid) else {
            return Vec::new();
        };
        let request = self.build_request(st, &windows);
        let result = match round_error {
            Some(e) => Err(e.clone()),
            None => {
                let queue = if *flushed {
                    Ok(())
                } else {
                    *flushed = true;
                    self.flush_queue(now)
                };
                queue.and_then(|()| {
                    self.api
                        .rx(&request)
                        .and_then(|resp| check_shape(&request, resp))
                })
            }
        };
        match result {
            Ok(resp) => {
                self.last_error.clear();
                self.remember(now, sid, &resp, &windows);
                if let (Some(updates), Some(offer)) = (self.updates, &resp.update) {
                    updates.offer(offer, now);
                }
                let Some(st) = self.states.get_mut(sid) else {
                    return Vec::new();
                };
                st.last_error.clear();
                st.reported = true;
                if resp.settings_version.is_some() && resp.settings_version != st.settings_version {
                    st.next_config_at = now; // something was changed on the server
                }
                if st.status != Some(resp.account.status) {
                    // Mapped, unmapped or reassigned: the settings and the allowance may differ.
                    st.status = Some(resp.account.status);
                    st.next_config_at = now;
                }
                let limits = match resp.account.status {
                    AccountStatus::Mapped => to_limit_statuses(&resp, &windows),
                    AccountStatus::Unassigned => self
                        .allowance_limit(sid, now, &windows)
                        .into_iter()
                        .collect(),
                    AccountStatus::Untracked => Vec::new(),
                };
                let mut actions = blocked_actions;
                if let Some(st) = self.states.get_mut(sid) {
                    actions.extend(st.enforcer.on_sample(&enforce, &limits));
                }
                actions
            }
            Err(e) => {
                if matches!(e, ApiError::Network(_)) {
                    *round_error = Some(e.clone());
                }
                self.enqueue(&request, now);
                let mut actions = blocked_actions;
                actions.extend(self.on_rx_failure(sid, &e, &enforce, now));
                actions
            }
        }
    }

    /// Host and page path of a browser window: from the address bar the helper read when there is
    /// one (exact, and the only source of a path), else the host from the service's own source or
    /// the title.
    fn site_of(&self, w: &Window) -> (Option<String>, Option<String>) {
        let id = w.ids.first().copied();
        let url = id.and_then(|id| self.ui.and_then(|ui| ui.window_url(id)));
        if let Some(url) = url {
            if let Some(host) = host_from_url_text(&url) {
                return (Some(host), path_from_url_text(&url));
            }
        }
        let host = id.and_then(|id| hostname_for(id, &w.title, &w.process, self.bars));
        (host, None)
    }

    /// The address bar of a browser window, only when it holds an address: text still being
    /// typed there is not sent.
    fn page_of(&self, w: &Window) -> Option<String> {
        let id = w.ids.first().copied()?;
        let url = self.ui?.window_url(id)?;
        host_from_url_text(&url).map(|_| url)
    }

    /// Split a sample by the block and allow lists: `(all that count, those the time limits may
    /// close, blocked)`. The blocked windows are in neither of the first two.
    fn split_by_access(
        &self,
        access: &Access,
        windows: Vec<Window>,
    ) -> (Vec<Window>, Vec<Window>, Vec<Window>) {
        if access.is_empty() {
            return (windows.clone(), windows, Vec::new());
        }
        let mut counted = Vec::new();
        let mut enforce = Vec::new();
        let mut blocked = Vec::new();
        for w in windows {
            let (host, path) = self.site_of(&w);
            let verdict = access.verdict(&w.process, host.as_deref(), path.as_deref());
            if wyt_platform::is_browser_process(&w.process) {
                // Host only, never the page path: the log is for diagnosis, not for watching.
                let key = format!("{}|{:?}|{:?}", w.process, host, verdict);
                let mut seen = self.sites_logged.borrow_mut();
                if seen.len() < 500 && seen.insert(key) {
                    log::info!(
                        "browser window of {}: site {:?} ({}) -> {:?}",
                        w.process,
                        host,
                        if host.is_some() { "known" } else { "not read" },
                        verdict
                    );
                }
            }
            match verdict {
                Verdict::Blocked => blocked.push(w),
                Verdict::Allowed => counted.push(w),
                Verdict::Neutral => {
                    counted.push(w.clone());
                    enforce.push(w);
                }
            }
        }
        (counted, enforce, blocked)
    }

    /// The default allowance of an `unassigned` account as a limit (CB-300), if the server told
    /// us the amount.
    fn allowance_limit(&mut self, sid: &str, now: i64, windows: &[Window]) -> Option<LimitStatus> {
        let daily = self.states.get(sid)?.default_daily?;
        let offset = (self.local_offset)(now);
        let limit = self
            .cache
            .default_allowance(now, sid, offset, daily, windows);
        self.persist_cache(now, false);
        Some(limit)
    }

    /// Keep what the answer says for offline enforcement (CB-201).
    fn remember(&mut self, now: i64, sid: &str, resp: &RxResponse, windows: &[Window]) {
        if !self.offline_enabled() {
            return;
        }
        let limits = resp
            .limits
            .iter()
            .map(|l| CachedLimit {
                id: l.id,
                name: l.name.clone(),
                locked: l.locked,
                remaining: l.remaining_seconds,
                total: l.total_seconds,
                current_slot: slot_text(l.current_slot.as_ref()),
                next_slot: slot_text(l.next_slot.as_ref()),
            })
            .collect();
        let titles = windows
            .iter()
            .zip(&resp.windows)
            .map(|(w, wl)| (w.title.clone(), wl.limit_ids.clone()))
            .collect();
        self.cache
            .record_rx(now, sid, resp.account.status, limits, titles);
        self.persist_cache(now, false);
    }

    /// Queue the sample that could not be sent. Accounts the server does not track are not
    /// queued: it would record nothing for them (CB-203).
    fn enqueue(&mut self, request: &RxRequest, now: i64) {
        let untracked = self
            .cache
            .status(&request.account.sid, now)
            .is_some_and(|s| s != AccountStatus::Mapped);
        if untracked {
            return;
        }
        if let Some(q) = &mut self.queue {
            q.push(
                QueuedSample {
                    ts: now,
                    account: request.account.clone(),
                    windows: request.windows.clone(),
                },
                now,
            );
        }
    }

    /// Send the queued samples in batches, oldest first (P3-10.2). `Ok` when the queue is empty.
    /// A batch the server refuses for good (`400`/`413`: skew, too old, malformed) is dropped
    /// with a log entry so it cannot block the queue forever (CB-216); any other failure keeps
    /// the batch, with its key, for the next attempt (CB-212).
    fn flush_queue(&mut self, now: i64) -> Result<(), ApiError> {
        for _ in 0..MAX_BATCHES_PER_STEP {
            let Some(queue) = self.queue.as_mut() else {
                return Ok(());
            };
            let Some(batch) = queue.next_batch(&self.last_error, now) else {
                return Ok(());
            };
            let n = batch.samples.len();
            match self.api.rx_batch(&batch) {
                Ok(_) => {
                    log::info!(
                        "sent {n} queued sample(s) (batch {})",
                        batch.idempotency_key
                    );
                    self.last_error.clear();
                }
                Err(ApiError::Rejected {
                    status,
                    code,
                    message,
                    ..
                }) if status == 400 || status == 413 => {
                    log::warn!(
                        "server refused a batch of {n} sample(s) ({code}: {message}); dropped"
                    );
                    self.last_error = one_line(&format!("batch dropped: {code}"));
                }
                Err(e) => return Err(e),
            }
            if let Some(q) = self.queue.as_mut() {
                q.ack();
            }
        }
        match &self.queue {
            Some(q) if !q.is_empty() => Err(ApiError::Malformed(
                "offline queue not drained yet".to_owned(),
            )),
            _ => Ok(()),
        }
    }

    fn build_request(&self, st: &AccountState<C>, windows: &[Window]) -> RxRequest {
        RxRequest {
            account: st.account.clone(),
            last_error: st.last_error.clone(),
            windows: windows
                .iter()
                .map(|w| RxWindow {
                    title: w.title.clone(),
                    hostname: self.site_of(w).0,
                    process: w.process.clone(),
                    path: w.path.clone(),
                    url: self.page_of(w),
                })
                .collect(),
        }
    }

    fn on_rx_failure(
        &mut self,
        sid: &str,
        e: &ApiError,
        windows: &[Window],
        now: i64,
    ) -> Vec<Action> {
        log::warn!("rx for {sid} failed: {e}");
        let text = one_line(&e.to_string());
        if let Some(st) = self.states.get_mut(sid) {
            st.last_error.clone_from(&text);
        }
        self.last_error = text;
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
        let status = self
            .states
            .get(sid)
            .and_then(|s| s.status)
            .or_else(|| self.cache.status(sid, now));
        // An unassigned account has its allowance locally, online or not (CB-300).
        if status == Some(AccountStatus::Unassigned) {
            if let Some(limit) = self.allowance_limit(sid, now, windows) {
                return self
                    .states
                    .get_mut(sid)
                    .map_or_else(Vec::new, |st| st.enforcer.on_cached(windows, &[limit], &[]));
            }
        }
        // Enforce from the cache while offline (CB-202..CB-206); without a usable entry the
        // plain offline rule applies (CB-102).
        let cached = if self.offline_enabled() {
            self.cache.evaluate(now, sid, windows)
        } else {
            None
        };
        if cached.is_some() {
            self.persist_cache(now, true);
        }
        let Some(st) = self.states.get_mut(sid) else {
            return Vec::new();
        };
        match cached {
            Some(ev) => st.enforcer.on_cached(windows, &ev.limits, &ev.unknown),
            None => st.enforcer.on_failure(windows),
        }
    }

    /// True if the helper of the account `sid` took the action. Dialogs and window closing go
    /// to that account's helper only (CB-311).
    fn to_helper(&self, sid: &str, action: &Action) -> bool {
        self.ui.is_some_and(|ui| ui.dispatch(sid, action))
    }

    fn execute(&self, sid: &str, actions: &[Action]) {
        for a in actions {
            // A shutdown would end the session of every other signed-in account too: sign this
            // account out instead.
            let downgraded;
            let a = match a {
                Action::EndSession(SessionEnd::Shutdown) if self.states.len() > 1 => {
                    log::info!("other accounts are signed in: signing {sid} out instead");
                    downgraded = Action::EndSession(SessionEnd::Logoff);
                    &downgraded
                }
                other => other,
            };
            let by_helper = self.to_helper(sid, a);
            match a {
                Action::Close { id, title } if by_helper => {
                    log::info!("asked the helper of {sid} to close '{title}' ({id})");
                }
                Action::Close { id, title } => match self.desktop.close_window(*id, title) {
                    Ok(outcome) => log::info!("close '{title}' ({id}): {outcome:?}"),
                    Err(e) => log::warn!("close '{title}' ({id}) failed: {e}"),
                },
                Action::Kill { id } if by_helper => {
                    log::info!("asked the helper of {sid} to end the program of window {id}");
                }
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
                Action::Warn(rows) => log::info!("time low for {sid}: {} window(s)", rows.len()),
                Action::AskClose(rows) => {
                    log::info!("time up for {sid}: {} window(s)", rows.len());
                }
                Action::OfflineNotice => {
                    log::warn!("server is unreachable, windows of {sid} will be closed");
                }
                Action::Blocked(titles) => {
                    log::info!("blocked for {sid}: {}", titles.join(", "));
                }
                Action::EndingSoon { kind, seconds } => {
                    log::info!("{sid} will be {} in {seconds}s", kind.describe());
                }
                Action::EndSession(kind) => {
                    if by_helper {
                        log::info!("asked the helper of {sid} to have it {}", kind.describe());
                    } else {
                        log::warn!("{sid} cannot be {}: it has no helper", kind.describe());
                    }
                }
                Action::Skipped(msg) => log::info!("{msg}"),
            }
        }
    }
}

/// What the child is told after asking for more time.
pub fn time_request_text(status: &str) -> String {
    match status {
        "sent" => "Your parent was asked. If they agree, you get more time.".to_owned(),
        "already_sent" => "You asked a moment ago. Please wait for your parent.".to_owned(),
        _ => "This account has no one to ask. Please talk to your parent.".to_owned(),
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
