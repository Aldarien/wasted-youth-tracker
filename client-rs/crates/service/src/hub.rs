//! The helper hub (P3-8.1, P3-8.3): accepts helper connections, registers each under the
//! session and account the *operating system* reports for the pipe client, and routes enforcer
//! actions to the helper of the right account.
//!
//! A helper's own words are never used for identity: `Hello.session` and `Hello.account` are only
//! compared with the verified identity to log a mismatch (an honest helper always matches; a
//! mismatch means a modified helper trying something).

use std::collections::BTreeMap;
use std::sync::{Mutex, MutexGuard};
use std::time::{Duration, Instant};

use wyt_core::protocol::AccountRef;
use wyt_core::{Action, RawWindow, SessionEnd};
use wyt_ipc::{HelperMessage, LimitRow, ServiceMessage};

use crate::pipe::{Connection, PipeServer};
use crate::runner::{AccountSource, ActiveAccount, EnumError, HelperUi};

/// Session 0 is the services session: no child can sit there, and a "helper" claiming to be
/// there is not one.
const SERVICES_SESSION: u32 = 0;
/// An accepted client that does not say `Hello` within this many polls is dropped.
const HELLO_POLLS: u32 = 30;
/// More unidentified clients than this are refused outright.
const MAX_PENDING: usize = 8;
/// How long the service waits for a helper to list its windows before it gives up for this round.
pub const ENUM_TIMEOUT: Duration = Duration::from_secs(3);
/// Shown when the server cannot be reached and windows are doomed (CB-102).
pub const OFFLINE_TEXT: &str = "Server is unreachable, please close all programs!";

/// Which session is in front (the console session; RDP is added by the session planner). Only a
/// tie-break now: every account with a helper is tracked, in front or not.
pub trait SessionSource: Send + Sync {
    fn active_session(&self) -> Option<u32>;
    /// The session has no display attached (fast user switching, closed RDP window): its user is
    /// still logged on. Default: every session is connected.
    fn is_disconnected(&self, _session: u32) -> bool {
        false
    }
}

/// Fixed answer, for tests.
#[derive(Debug, Clone, Copy)]
pub struct FixedSession(pub Option<u32>);

impl SessionSource for FixedSession {
    fn active_session(&self) -> Option<u32> {
        self.0
    }
}

struct Helper {
    conn: Box<dyn Connection>,
    account: AccountRef,
    pid: u32,
}

struct Pending {
    conn: Box<dyn Connection>,
    polls: u32,
}

struct Inner<S> {
    server: S,
    pending: Vec<Pending>,
    helpers: BTreeMap<u32, Helper>,
    /// Last `set_show_errors` value; new helpers are told when it is on.
    show_errors: bool,
    /// Id of the last `ListWindows` request.
    next_request: u64,
    /// Session each enumerated window came from, so a close goes to the helper that can see it.
    window_session: BTreeMap<u64, u32>,
    /// Address-bar text of the browser windows the helpers could read.
    window_url: BTreeMap<u64, String>,
    /// Titles from the last listing of each window, for the checks the service makes itself: it
    /// cannot look into the child session. A window missing from the last listing is gone.
    window_title: BTreeMap<u64, String>,
    /// Accounts whose child pressed "ask for more time", not yet sent to the server.
    time_requests: Vec<AccountRef>,
}

pub struct HelperHub<S: PipeServer> {
    inner: Mutex<Inner<S>>,
    sessions: Box<dyn SessionSource>,
    enum_timeout: Duration,
}

impl<S: PipeServer> std::fmt::Debug for HelperHub<S> {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.debug_struct("HelperHub").finish_non_exhaustive()
    }
}

/// The message that shows an enforcer action to the child, if it is a UI action.
pub fn message_for(action: &Action) -> Option<ServiceMessage> {
    let rows = |r: &[wyt_core::action::LimitTitle]| {
        r.iter()
            .map(|l| LimitRow {
                limit_id: l.limit_id,
                title: l.title.clone(),
            })
            .collect()
    };
    match action {
        Action::Warn(r) => Some(ServiceMessage::ShowWarning { rows: rows(r) }),
        Action::AskClose(r) => Some(ServiceMessage::ShowTimeUp {
            rows: rows(r),
            message: None,
        }),
        Action::OfflineNotice => Some(ServiceMessage::ShowTimeUp {
            rows: Vec::new(),
            message: Some(OFFLINE_TEXT.to_owned()),
        }),
        Action::Close { id, title } => Some(ServiceMessage::CloseWindow {
            hwnd: *id,
            title: title.clone(),
        }),
        // Enforcement is disabled: the would-be action is shown in the debug window (CB-092/093).
        Action::Skipped(text) => Some(ServiceMessage::ShowError { text: text.clone() }),
        Action::Blocked(titles) => Some(ServiceMessage::ShowTimeUp {
            rows: Vec::new(),
            message: Some(format!(
                "This is blocked here and will be closed:\n{}",
                titles.join("\n")
            )),
        }),
        Action::EndingSoon { kind, seconds } => Some(ServiceMessage::ShowEnding {
            message: format!(
                "This account will be {} in {seconds} seconds. Save your work.",
                kind.describe()
            ),
            can_ask: true,
        }),
        Action::EndSession(kind) => Some(ServiceMessage::EndSession {
            kind: match kind {
                SessionEnd::Lock => "lock",
                SessionEnd::Logoff => "logoff",
                SessionEnd::Shutdown => "shutdown",
                SessionEnd::None => return None,
            }
            .to_owned(),
        }),
        Action::Kill { .. } | Action::KillProcess { .. } => None,
    }
}

fn lock<T>(m: &Mutex<T>) -> MutexGuard<'_, T> {
    m.lock().unwrap_or_else(std::sync::PoisonError::into_inner)
}

impl<S: PipeServer> HelperHub<S> {
    pub fn new(server: S, sessions: Box<dyn SessionSource>) -> Self {
        Self {
            inner: Mutex::new(Inner {
                server,
                pending: Vec::new(),
                helpers: BTreeMap::new(),
                show_errors: false,
                next_request: 0,
                window_session: BTreeMap::new(),
                window_url: BTreeMap::new(),
                window_title: BTreeMap::new(),
                time_requests: Vec::new(),
            }),
            sessions,
            enum_timeout: ENUM_TIMEOUT,
        }
    }

    /// How long to wait for a helper's window list (tests use a short one).
    #[must_use]
    pub fn with_enum_timeout(mut self, timeout: Duration) -> Self {
        self.enum_timeout = timeout;
        self
    }

    /// Sessions that currently have a registered helper (ascending).
    pub fn connected_sessions(&self) -> Vec<u32> {
        lock(&self.inner).helpers.keys().copied().collect()
    }

    /// Send `msg` to the helper of `session`; a dead connection is dropped. True if delivered.
    pub fn send_to_session(&self, session: u32, msg: &ServiceMessage) -> bool {
        let mut inner = lock(&self.inner);
        let Some(h) = inner.helpers.get_mut(&session) else {
            return false;
        };
        match h.conn.send(msg) {
            Ok(()) => true,
            Err(e) => {
                log::warn!("helper in session {session} is gone ({e})");
                inner.helpers.remove(&session);
                false
            }
        }
    }

    /// The session whose verified account is `sid`; the active session wins a tie.
    fn session_of(&self, inner: &Inner<S>, sid: &str) -> Option<u32> {
        let active = self.sessions.active_session();
        let matching = |s: &u32| inner.helpers.get(s).is_some_and(|h| h.account.sid == sid);
        active
            .filter(matching)
            .or_else(|| inner.helpers.keys().copied().find(matching))
    }
}

impl<S: PipeServer> AccountSource for HelperHub<S> {
    /// Every account that has a verified helper, once per SID (CB-310). The sessions of an
    /// account are those its helpers run in; it is connected while one of them has a display.
    fn accounts(&self) -> Vec<ActiveAccount> {
        let inner = lock(&self.inner);
        let mut out: Vec<ActiveAccount> = Vec::new();
        for (session, h) in &inner.helpers {
            let connected = !self.sessions.is_disconnected(*session);
            match out.iter_mut().find(|a| a.account.sid == h.account.sid) {
                Some(a) => {
                    a.sessions.push(*session);
                    a.connected |= connected;
                }
                None => out.push(ActiveAccount {
                    account: h.account.clone(),
                    sessions: vec![*session],
                    connected,
                }),
            }
        }
        out
    }
}
impl<S: PipeServer> HelperUi for HelperHub<S> {
    fn set_show_errors(&self, enabled: bool) {
        let mut inner = lock(&self.inner);
        if inner.show_errors == enabled {
            return;
        }
        inner.show_errors = enabled;
        let msg = ServiceMessage::ShowErrors { enabled };
        inner.helpers.retain(|session, h| match h.conn.send(&msg) {
            Ok(()) => true,
            Err(e) => {
                log::warn!("helper in session {session} is gone ({e})");
                false
            }
        });
    }

    fn poll(&self) {
        let mut inner = lock(&self.inner);
        let inner = &mut *inner;
        // Accept.
        loop {
            match inner.server.try_accept() {
                Ok(Some(conn)) => {
                    if inner.pending.len() >= MAX_PENDING {
                        log::warn!("too many unidentified pipe clients, refusing one");
                    } else {
                        inner.pending.push(Pending { conn, polls: 0 });
                    }
                }
                Ok(None) => break,
                Err(e) => {
                    log::warn!("pipe accept failed: {e}");
                    break;
                }
            }
        }
        // Identify.
        let pending = std::mem::take(&mut inner.pending);
        for mut p in pending {
            match p.conn.try_recv() {
                Ok(Some(HelperMessage::Hello {
                    pid,
                    session: claimed_session,
                    account: claimed_account,
                })) => register(inner, p.conn, pid, claimed_session, claimed_account),
                // A one-shot connection: the child pressed "ask for more time". Who asked comes
                // from the pipe client's token, never from the message.
                Ok(Some(HelperMessage::RequestTime)) => match p.conn.peer() {
                    Ok(peer) if peer.session != SERVICES_SESSION => {
                        if !inner.time_requests.contains(&peer.account) {
                            inner.time_requests.push(peer.account);
                        }
                    }
                    Ok(_) => log::warn!("time request from session 0 refused"),
                    Err(e) => log::warn!("could not verify the sender of a time request: {e}"),
                },
                Ok(Some(other)) => log::warn!("pipe client sent {other:?} before Hello, dropped"),
                Ok(None) if p.polls < HELLO_POLLS => {
                    p.polls += 1;
                    inner.pending.push(p);
                }
                Ok(None) => log::warn!("pipe client never said Hello, dropped"),
                Err(e) => log::debug!("pipe client dropped before Hello: {e}"),
            }
        }
        // Read from the registered helpers.
        let mut dead = Vec::new();
        for (session, h) in &mut inner.helpers {
            loop {
                match h.conn.try_recv() {
                    Ok(None) => break,
                    Ok(Some(HelperMessage::Ack | HelperMessage::RequestTime)) => {}
                    // A late answer to a window list that already timed out.
                    Ok(Some(HelperMessage::Windows { .. })) => {}
                    Ok(Some(HelperMessage::Error { message })) => {
                        log::warn!(
                            "helper (session {session}, pid {}) failed: {message}",
                            h.pid
                        );
                    }
                    Ok(Some(HelperMessage::Hello { .. })) => {
                        log::warn!("helper in session {session} sent a second Hello, dropped");
                        dead.push(*session);
                        break;
                    }
                    Err(e) => {
                        log::info!("helper in session {session} disconnected ({e})");
                        dead.push(*session);
                        break;
                    }
                }
            }
        }
        for s in dead {
            inner.helpers.remove(&s);
        }
    }

    fn dispatch(&self, sid: &str, action: &Action) -> bool {
        let inner = lock(&self.inner);
        // Ending the program of a window that survived the polite close is also done by the helper:
        // the service cannot reach the windows of the child's session.
        let msg = match action {
            Action::Kill { id } => Some(ServiceMessage::KillWindow {
                hwnd: *id,
                title: inner.window_title.get(id).cloned().unwrap_or_default(),
            }),
            other => message_for(other),
        };
        let Some(msg) = msg else {
            return false;
        };
        let session = {
            // A close goes to the helper whose session the window was enumerated in (an account
            // can be logged on in several sessions); everything else to its main session.
            let owner = match action {
                Action::Close { id, .. } | Action::Kill { id } => inner
                    .window_session
                    .get(id)
                    .copied()
                    .filter(|s| inner.helpers.get(s).is_some_and(|h| h.account.sid == sid)),
                _ => None,
            };
            match owner.or_else(|| self.session_of(&inner, sid)) {
                Some(s) => s,
                None => return false,
            }
        };
        drop(inner);
        self.send_to_session(session, &msg)
    }

    fn lists_windows(&self) -> bool {
        true
    }

    fn window_url(&self, id: u64) -> Option<String> {
        lock(&self.inner).window_url.get(&id).cloned()
    }

    fn window_title(&self, id: u64) -> Option<String> {
        lock(&self.inner).window_title.get(&id).cloned()
    }

    fn take_time_requests(&self) -> Vec<AccountRef> {
        std::mem::take(&mut lock(&self.inner).time_requests)
    }

    fn notify(&self, sid: &str, text: &str) -> bool {
        let session = {
            let inner = lock(&self.inner);
            match self.session_of(&inner, sid) {
                Some(s) => s,
                None => return false,
            }
        };
        self.send_to_session(
            session,
            &ServiceMessage::ShowTimeUp {
                rows: Vec::new(),
                message: Some(text.to_owned()),
            },
        )
    }

    /// Ask the helper of every session of `sid` for its windows (the service itself, in session
    /// 0, cannot see them). One request id per call; a stale answer of an earlier, timed-out call
    /// is ignored. A helper that dies, answers with an error or stays silent for the timeout
    /// counts as failed; the windows of the helpers that did answer are still returned.
    fn enumerate_windows(&self, sid: &str) -> Result<Vec<RawWindow>, EnumError> {
        let (request, mut waiting) = {
            let mut inner = lock(&self.inner);
            let sessions: Vec<u32> = inner
                .helpers
                .iter()
                .filter(|(_, h)| h.account.sid == sid)
                .map(|(s, _)| *s)
                .collect();
            if sessions.is_empty() {
                return Err(EnumError::NoHelper);
            }
            inner.next_request += 1;
            let request = inner.next_request;
            let msg = ServiceMessage::ListWindows { request };
            let mut sent = Vec::new();
            for s in sessions {
                let ok = inner
                    .helpers
                    .get_mut(&s)
                    .is_some_and(|h| h.conn.send(&msg).is_ok());
                if ok {
                    sent.push(s);
                } else {
                    log::warn!("helper in session {s} is gone (could not ask for its windows)");
                    inner.helpers.remove(&s);
                }
            }
            if sent.is_empty() {
                return Err(EnumError::NoHelper);
            }
            (request, sent)
        };

        let deadline = Instant::now() + self.enum_timeout;
        let mut windows: Vec<(u32, RawWindow, Option<String>)> = Vec::new();
        let mut answered = 0usize;
        let mut failures: Vec<String> = Vec::new();
        loop {
            {
                let mut inner = lock(&self.inner);
                let mut still = Vec::new();
                for s in waiting {
                    let Some(h) = inner.helpers.get_mut(&s) else {
                        failures.push(format!("helper in session {s} is gone"));
                        continue;
                    };
                    let mut dead = false;
                    let mut done = false;
                    loop {
                        match h.conn.try_recv() {
                            Ok(Some(HelperMessage::Windows {
                                request: r,
                                windows: list,
                                truncated,
                                ..
                            })) if r == request => {
                                if truncated {
                                    log::warn!(
                                        "helper in session {s} cut its window list to fit one message"
                                    );
                                }
                                windows.extend(list.into_iter().map(|w| {
                                    (
                                        s,
                                        RawWindow {
                                            id: w.id,
                                            title: w.title,
                                            process: w.process,
                                        },
                                        w.url,
                                    )
                                }));
                                answered += 1;
                                done = true;
                                break;
                            }
                            // An answer to an earlier request that timed out, or an Ack of a
                            // dialog: not what we wait for.
                            Ok(Some(
                                HelperMessage::Windows { .. }
                                | HelperMessage::Ack
                                | HelperMessage::RequestTime,
                            )) => {}
                            Ok(Some(HelperMessage::Error { message })) => {
                                failures.push(format!("helper in session {s}: {message}"));
                                done = true;
                                break;
                            }
                            Ok(Some(HelperMessage::Hello { .. })) => {
                                failures.push(format!("helper in session {s} sent a second Hello"));
                                dead = true;
                                break;
                            }
                            Ok(None) => break,
                            Err(e) => {
                                failures
                                    .push(format!("helper in session {s} died mid-request ({e})"));
                                dead = true;
                                break;
                            }
                        }
                    }
                    if dead {
                        inner.helpers.remove(&s);
                    } else if !done {
                        still.push(s);
                    }
                }
                waiting = still;
            }
            if waiting.is_empty() {
                break;
            }
            if Instant::now() >= deadline {
                for s in &waiting {
                    failures.push(format!(
                        "helper in session {s} did not answer within {} ms",
                        self.enum_timeout.as_millis()
                    ));
                }
                break;
            }
            std::thread::sleep(Duration::from_millis(5));
        }

        if answered == 0 {
            return Err(EnumError::Failed(failures.join("; ")));
        }
        if !failures.is_empty() {
            log::warn!(
                "window list of {sid} is incomplete: {}",
                failures.join("; ")
            );
        }
        let mut inner = lock(&self.inner);
        let mine: Vec<u32> = inner
            .helpers
            .iter()
            .filter(|(_, h)| h.account.sid == sid)
            .map(|(s, _)| *s)
            .collect();
        let stale: Vec<u64> = inner
            .window_session
            .iter()
            .filter(|(_, s)| mine.contains(s))
            .map(|(id, _)| *id)
            .collect();
        for id in stale {
            inner.window_url.remove(&id);
            inner.window_title.remove(&id);
        }
        inner.window_session.retain(|_, s| !mine.contains(s));
        for (s, w, url) in &windows {
            inner.window_session.insert(w.id, *s);
            inner.window_title.insert(w.id, w.title.clone());
            if let Some(url) = url {
                inner.window_url.insert(w.id, url.clone());
            }
        }
        Ok(windows.into_iter().map(|(_, w, _)| w).collect())
    }
}

/// Register a helper under what the OS says it is.
fn register<S>(
    inner: &mut Inner<S>,
    mut conn: Box<dyn Connection>,
    pid: u32,
    claimed_session: u32,
    claimed_account: Option<wyt_ipc::AccountClaim>,
) {
    let peer = match conn.peer() {
        Ok(p) => p,
        Err(e) => {
            log::warn!("could not verify a pipe client, dropped: {e}");
            return;
        }
    };
    if peer.session == SERVICES_SESSION {
        log::warn!("pipe client in session 0 refused");
        return;
    }
    let claim_matches = claimed_session == peer.session
        && !matches!(&claimed_account, Some(a) if a.sid != peer.account.sid);
    if !claim_matches {
        log::warn!(
            "helper pid {pid} claimed session {claimed_session} / account {:?}, but the OS says \
             session {} / {}: using the OS values",
            claimed_account.map(|a| a.sid),
            peer.session,
            peer.account.sid
        );
    }
    if conn.send(&ServiceMessage::Ack).is_err() {
        return;
    }
    // The default is "off": only an enabled setting needs telling.
    if inner.show_errors
        && conn
            .send(&ServiceMessage::ShowErrors { enabled: true })
            .is_err()
    {
        return;
    }
    log::info!(
        "helper connected: session {}, account {} ({}), pid {}",
        peer.session,
        peer.account.name,
        peer.account.sid,
        peer.pid
    );
    // A new helper replaces an older one of the same session (it was restarted).
    inner.helpers.insert(
        peer.session,
        Helper {
            conn,
            account: peer.account,
            pid: peer.pid,
        },
    );
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::pipe::{FakeClient, FakePipeHandle, FakePipeServer, PeerIdentity};
    use wyt_core::action::LimitTitle;
    use wyt_ipc::AccountClaim;

    const KID: &str = "S-1-5-21-1-2-3-1001";
    const PARENT: &str = "S-1-5-21-1-2-3-1000";

    fn acct(sid: &str, name: &str) -> AccountRef {
        AccountRef {
            sid: sid.into(),
            name: name.into(),
        }
    }

    fn tracked(sid: &str, name: &str, sessions: &[u32], connected: bool) -> ActiveAccount {
        ActiveAccount {
            account: acct(sid, name),
            sessions: sessions.to_vec(),
            connected,
        }
    }

    struct DisconnectedSessions(Vec<u32>);
    impl SessionSource for DisconnectedSessions {
        fn active_session(&self) -> Option<u32> {
            None
        }
        fn is_disconnected(&self, session: u32) -> bool {
            self.0.contains(&session)
        }
    }

    fn identity(session: u32, sid: &str, name: &str) -> PeerIdentity {
        PeerIdentity {
            session,
            account: acct(sid, name),
            pid: 4000 + session,
        }
    }

    fn hello(session: u32, claim: Option<(&str, &str)>) -> HelperMessage {
        HelperMessage::Hello {
            pid: 1,
            session,
            account: claim.map(|(sid, name)| AccountClaim {
                sid: sid.into(),
                name: name.into(),
            }),
        }
    }

    fn setup(active: Option<u32>) -> (HelperHub<FakePipeServer>, FakePipeHandle) {
        let (server, handle) = FakePipeServer::new();
        (
            HelperHub::new(server, Box::new(FixedSession(active))),
            handle,
        )
    }

    fn connect(
        hub: &HelperHub<FakePipeServer>,
        h: &FakePipeHandle,
        os: PeerIdentity,
        hello_msg: HelperMessage,
    ) -> FakeClient {
        let c = h.connect(os);
        c.send(hello_msg);
        hub.poll();
        c
    }

    fn warn() -> Action {
        Action::Warn(vec![LimitTitle {
            limit_id: 3,
            title: "Game".into(),
        }])
    }

    #[test]
    fn a_helper_is_registered_under_the_os_identity_and_acked() {
        let (hub, h) = setup(Some(1));
        let c = connect(&hub, &h, identity(1, KID, "kid"), hello(1, None));
        assert_eq!(hub.connected_sessions(), vec![1]);
        assert_eq!(hub.accounts(), vec![tracked(KID, "kid", &[1], true)]);
        assert_eq!(c.received(), vec![ServiceMessage::Ack]);
    }

    #[test]
    fn spoofed_account_and_session_in_hello_are_ignored() {
        // The child's helper (really session 2, account kid) claims to be the parent in session 1.
        let (hub, h) = setup(Some(2));
        connect(
            &hub,
            &h,
            identity(2, KID, "kid"),
            hello(1, Some((PARENT, "parent"))),
        );
        assert_eq!(hub.connected_sessions(), vec![2]);
        assert_eq!(hub.accounts(), vec![tracked(KID, "kid", &[2], true)]);
    }

    #[test]
    fn a_spoofed_session_cannot_take_over_another_sessions_helper() {
        let (hub, h) = setup(Some(1));
        let parent = connect(&hub, &h, identity(1, PARENT, "parent"), hello(1, None));
        // The kid's helper claims session 1.
        connect(
            &hub,
            &h,
            identity(2, KID, "kid"),
            hello(1, Some((PARENT, "parent"))),
        );
        assert_eq!(hub.connected_sessions(), vec![1, 2]);
        // Both accounts are tracked, each under what the OS says (CB-310).
        assert_eq!(
            hub.accounts(),
            vec![
                tracked(PARENT, "parent", &[1], true),
                tracked(KID, "kid", &[2], true)
            ]
        );
        // And a warning for the kid goes to the kid's helper only.
        assert!(hub.dispatch(KID, &warn()));
        assert_eq!(parent.received(), vec![ServiceMessage::Ack]);
    }

    #[test]
    fn session_zero_is_refused_even_if_the_os_says_so() {
        let (hub, h) = setup(Some(0));
        connect(&hub, &h, identity(0, KID, "kid"), hello(0, None));
        assert!(hub.connected_sessions().is_empty());
        assert!(hub.accounts().is_empty());
    }

    #[test]
    fn every_account_with_a_helper_is_tracked_not_only_the_active_one() {
        let (hub, h) = setup(Some(1));
        assert!(hub.accounts().is_empty());
        connect(&hub, &h, identity(2, KID, "kid"), hello(2, None));
        assert_eq!(hub.accounts(), vec![tracked(KID, "kid", &[2], true)]);
        let (hub, _h) = setup(None);
        assert!(hub.accounts().is_empty());
    }

    #[test]
    fn one_account_in_two_sessions_is_one_tracked_account() {
        let (server, h) = FakePipeServer::new();
        let hub = HelperHub::new(server, Box::new(DisconnectedSessions(vec![2])));
        connect(&hub, &h, identity(1, KID, "kid"), hello(1, None));
        connect(&hub, &h, identity(2, KID, "kid"), hello(2, None));
        connect(&hub, &h, identity(3, PARENT, "parent"), hello(3, None));
        assert_eq!(
            hub.accounts(),
            vec![
                tracked(KID, "kid", &[1, 2], true),
                tracked(PARENT, "parent", &[3], true)
            ]
        );
    }

    #[test]
    fn a_disconnected_session_marks_its_account_disconnected() {
        let (server, h) = FakePipeServer::new();
        let hub = HelperHub::new(server, Box::new(DisconnectedSessions(vec![1])));
        connect(&hub, &h, identity(1, KID, "kid"), hello(1, None));
        assert_eq!(hub.accounts(), vec![tracked(KID, "kid", &[1], false)]);
    }

    #[test]
    fn a_message_before_hello_gets_the_client_dropped() {
        let (hub, h) = setup(Some(1));
        let c = h.connect(identity(1, KID, "kid"));
        c.send(HelperMessage::Ack);
        hub.poll();
        assert!(hub.connected_sessions().is_empty());
        hub.poll();
        assert!(c.is_closed());
    }

    #[test]
    fn a_silent_client_is_dropped_after_a_while() {
        let (hub, h) = setup(Some(1));
        let c = h.connect(identity(1, KID, "kid"));
        for _ in 0..HELLO_POLLS {
            hub.poll();
        }
        assert!(!c.is_closed());
        hub.poll();
        assert!(c.is_closed());
    }

    #[test]
    fn actions_go_to_the_helper_of_the_account_they_belong_to() {
        let (hub, h) = setup(Some(1));
        let kid = connect(&hub, &h, identity(1, KID, "kid"), hello(1, None));
        let other = connect(&hub, &h, identity(2, PARENT, "parent"), hello(2, None));
        assert!(hub.dispatch(KID, &warn()));
        assert_eq!(kid.received().len(), 2); // Ack + warning
        assert_eq!(other.received(), vec![ServiceMessage::Ack]);
        assert!(
            !hub.dispatch("S-1-5-21-9-9-9-1", &warn()),
            "unknown account"
        );
    }

    #[test]
    fn the_active_session_wins_when_one_account_has_two_helpers() {
        let (hub, h) = setup(Some(3));
        let a = connect(&hub, &h, identity(2, KID, "kid"), hello(2, None));
        let b = connect(&hub, &h, identity(3, KID, "kid"), hello(3, None));
        assert!(hub.dispatch(KID, &warn()));
        assert_eq!(a.received().len(), 1);
        assert_eq!(b.received().len(), 2);
    }

    #[test]
    fn killing_a_process_by_pid_is_not_sent_to_a_helper() {
        let (hub, h) = setup(Some(1));
        connect(&hub, &h, identity(1, KID, "kid"), hello(1, None));
        assert!(!hub.dispatch(KID, &Action::KillProcess { pid: 5 }));
    }

    #[test]
    fn ending_the_program_of_a_window_goes_to_the_helper_that_listed_it_with_its_listed_title() {
        let (hub, h) = setup(Some(1));
        let console = connect(&hub, &h, identity(1, KID, "kid"), hello(1, None));
        let rdp = connect(&hub, &h, identity(2, KID, "kid"), hello(2, None));
        console.auto_list_windows(vec![wi(10, "Console game")]);
        rdp.auto_list_windows(vec![wi(20, "RDP game")]);
        listed(&hub, KID).unwrap();

        assert!(hub.dispatch(KID, &Action::Kill { id: 20 }));

        assert!(rdp.received().iter().any(|m| matches!(
            m,
            ServiceMessage::KillWindow { hwnd: 20, title } if title == "RDP game"
        )));
        assert!(!console
            .received()
            .iter()
            .any(|m| matches!(m, ServiceMessage::KillWindow { .. })));
    }

    #[test]
    fn the_service_knows_titles_only_as_of_the_last_listing() {
        use crate::runner::HelperUi;
        let (hub, h) = setup(Some(1));
        let c = connect(&hub, &h, identity(1, KID, "kid"), hello(1, None));
        c.auto_list_windows(vec![wi(10, "Game one"), wi(11, "Game two")]);
        listed(&hub, KID).unwrap();
        assert_eq!(hub.window_title(10).as_deref(), Some("Game one"));

        // The next listing lacks window 10: it is gone, and a lookup says so.
        c.auto_list_windows(vec![wi(11, "Game two renamed")]);
        listed(&hub, KID).unwrap();
        assert_eq!(hub.window_title(10), None);
        assert_eq!(hub.window_title(11).as_deref(), Some("Game two renamed"));
    }

    #[test]
    fn skipped_actions_reach_the_helper_as_error_text() {
        // CB-092
        let (hub, h) = setup(Some(1));
        let c = connect(&hub, &h, identity(1, KID, "kid"), hello(1, None));
        assert!(hub.dispatch(
            KID,
            &Action::Skipped("enforcement disabled: kill process 5".into())
        ));
        assert_eq!(
            c.received()[1],
            ServiceMessage::ShowError {
                text: "enforcement disabled: kill process 5".into()
            }
        );
    }

    #[test]
    fn show_errors_is_pushed_to_connected_helpers_and_to_new_ones() {
        // CB-014
        let (hub, h) = setup(Some(1));
        let a = connect(&hub, &h, identity(1, KID, "kid"), hello(1, None));
        hub.set_show_errors(false);
        assert_eq!(
            a.received(),
            vec![ServiceMessage::Ack],
            "unchanged: nothing sent"
        );
        hub.set_show_errors(true);
        hub.set_show_errors(true);
        let on = ServiceMessage::ShowErrors { enabled: true };
        assert_eq!(a.received(), vec![ServiceMessage::Ack, on.clone()]);
        let b = connect(&hub, &h, identity(2, PARENT, "parent"), hello(2, None));
        assert_eq!(b.received(), vec![ServiceMessage::Ack, on]);
        hub.set_show_errors(false);
        assert_eq!(
            b.received().last(),
            Some(&ServiceMessage::ShowErrors { enabled: false })
        );
    }

    #[test]
    fn a_hung_up_helper_is_forgotten_and_a_restart_replaces_it() {
        let (hub, h) = setup(Some(1));
        let c = connect(&hub, &h, identity(1, KID, "kid"), hello(1, None));
        c.hang_up();
        hub.poll();
        assert!(hub.connected_sessions().is_empty());
        assert!(!hub.dispatch(KID, &warn()));
        let c2 = connect(&hub, &h, identity(1, KID, "kid"), hello(1, None));
        assert_eq!(hub.connected_sessions(), vec![1]);
        assert!(hub.dispatch(KID, &warn()));
        assert_eq!(c2.received().len(), 2);
    }

    #[test]
    fn a_second_helper_in_a_session_replaces_the_first() {
        let (hub, h) = setup(Some(1));
        let old = connect(&hub, &h, identity(1, KID, "kid"), hello(1, None));
        let new = connect(&hub, &h, identity(1, KID, "kid"), hello(1, None));
        assert!(old.is_closed());
        assert!(hub.dispatch(KID, &warn()));
        assert_eq!(new.received().len(), 2);
    }

    #[test]
    fn a_second_hello_drops_the_helper() {
        let (hub, h) = setup(Some(1));
        let c = connect(&hub, &h, identity(1, KID, "kid"), hello(1, None));
        c.send(hello(1, None));
        hub.poll();
        assert!(hub.connected_sessions().is_empty());
    }

    #[test]
    fn too_many_unidentified_clients_are_refused() {
        let (hub, h) = setup(Some(1));
        let clients: Vec<_> = (0..MAX_PENDING + 3)
            .map(|_| h.connect(identity(1, KID, "kid")))
            .collect();
        hub.poll();
        assert_eq!(clients.iter().filter(|c| c.is_closed()).count(), 3);
    }

    #[test]
    fn actions_map_to_messages() {
        assert_eq!(
            message_for(&warn()),
            Some(ServiceMessage::ShowWarning {
                rows: vec![LimitRow {
                    limit_id: 3,
                    title: "Game".into()
                }]
            })
        );
        assert_eq!(
            message_for(&Action::AskClose(vec![])),
            Some(ServiceMessage::ShowTimeUp {
                rows: vec![],
                message: None
            })
        );
        assert_eq!(
            message_for(&Action::OfflineNotice),
            Some(ServiceMessage::ShowTimeUp {
                rows: vec![],
                message: Some(OFFLINE_TEXT.into())
            })
        );
        assert_eq!(
            message_for(&Action::Close {
                id: 9,
                title: "t".into()
            }),
            Some(ServiceMessage::CloseWindow {
                hwnd: 9,
                title: "t".into()
            })
        );
    }

    // ---- window enumeration by the helpers (HI-22) ----

    use std::time::Duration;
    use wyt_core::RawWindow;
    use wyt_ipc::WindowInfo;

    fn wi(id: u64, title: &str) -> WindowInfo {
        WindowInfo {
            id,
            title: title.into(),
            process: "p.exe".into(),
            url: None,
        }
    }

    fn raw(id: u64, title: &str) -> RawWindow {
        RawWindow {
            id,
            title: title.into(),
            process: "p.exe".into(),
        }
    }

    fn listed(hub: &HelperHub<FakePipeServer>, sid: &str) -> Result<Vec<RawWindow>, EnumError> {
        hub.enumerate_windows(sid)
    }

    #[test]
    fn the_windows_come_from_the_helper_of_that_account() {
        let (hub, h) = setup(Some(1));
        let c = connect(&hub, &h, identity(1, KID, "kid"), hello(1, None));
        c.auto_list_windows(vec![wi(5, "Minecraft")]);
        assert_eq!(listed(&hub, KID), Ok(vec![raw(5, "Minecraft")]));
        assert_eq!(
            c.received().last(),
            Some(&ServiceMessage::ListWindows { request: 1 })
        );
        assert!(hub.lists_windows());
    }

    #[test]
    fn an_account_without_a_helper_has_no_windows_and_nobody_else_is_asked() {
        let (hub, h) = setup(Some(1));
        let parent = connect(&hub, &h, identity(1, PARENT, "parent"), hello(1, None));
        parent.auto_list_windows(vec![wi(1, "Parent mail")]);
        assert_eq!(listed(&hub, KID), Err(EnumError::NoHelper));
        // The parent's helper was not asked for the kid's windows (CB-311).
        assert_eq!(parent.received(), vec![ServiceMessage::Ack]);
    }

    #[test]
    fn the_windows_of_all_sessions_of_an_account_are_merged_and_closes_find_their_session() {
        let (hub, h) = setup(Some(1));
        let console = connect(&hub, &h, identity(1, KID, "kid"), hello(1, None));
        let rdp = connect(&hub, &h, identity(2, KID, "kid"), hello(2, None));
        console.auto_list_windows(vec![wi(10, "Console game")]);
        rdp.auto_list_windows(vec![wi(20, "RDP game")]);
        let mut got = listed(&hub, KID).unwrap();
        got.sort_by_key(|w| w.id);
        assert_eq!(got, vec![raw(10, "Console game"), raw(20, "RDP game")]);
        // A close of the window seen in session 2 goes to session 2's helper, not the active one.
        let close = Action::Close {
            id: 20,
            title: "RDP game".into(),
        };
        assert!(hub.dispatch(KID, &close));
        assert!(rdp
            .received()
            .iter()
            .any(|m| matches!(m, ServiceMessage::CloseWindow { hwnd: 20, .. })));
        assert!(!console
            .received()
            .iter()
            .any(|m| matches!(m, ServiceMessage::CloseWindow { .. })));
    }

    #[test]
    fn a_helper_that_dies_mid_request_is_dropped_and_reported() {
        let (hub, h) = setup(Some(1));
        let c = connect(&hub, &h, identity(1, KID, "kid"), hello(1, None));
        c.die_when_asked_for_windows();
        match listed(&hub, KID) {
            Err(EnumError::Failed(why)) => assert!(why.contains("died mid-request"), "{why}"),
            other => panic!("{other:?}"),
        }
        assert!(
            hub.connected_sessions().is_empty(),
            "the dead helper stays registered"
        );
        assert_eq!(listed(&hub, KID), Err(EnumError::NoHelper));
    }

    #[test]
    fn a_helper_that_never_answers_times_out_and_stays_registered() {
        let (hub, h) = setup(Some(1));
        let hub = hub.with_enum_timeout(Duration::from_millis(30));
        connect(&hub, &h, identity(1, KID, "kid"), hello(1, None));
        match listed(&hub, KID) {
            Err(EnumError::Failed(why)) => assert!(why.contains("did not answer"), "{why}"),
            other => panic!("{other:?}"),
        }
        assert_eq!(hub.connected_sessions(), vec![1]);
    }

    #[test]
    fn a_late_answer_to_an_earlier_request_is_not_taken_for_the_current_one() {
        let (hub, h) = setup(Some(1));
        let c = connect(&hub, &h, identity(1, KID, "kid"), hello(1, None));
        // Request 1 timed out earlier; its answer arrives while request 2 is pending.
        lock(&hub.inner).next_request = 1;
        c.send(HelperMessage::Windows {
            request: 1,
            windows: vec![wi(1, "Old")],
            foreground: None,
            truncated: false,
        });
        c.auto_list_windows(vec![wi(2, "New")]);
        assert_eq!(listed(&hub, KID), Ok(vec![raw(2, "New")]));
    }

    #[test]
    fn a_helper_error_fails_the_request_with_its_message() {
        let (hub, h) = setup(Some(1));
        let c = connect(&hub, &h, identity(1, KID, "kid"), hello(1, None));
        c.send(HelperMessage::Error {
            message: "no desktop".into(),
        });
        match listed(&hub, KID) {
            Err(EnumError::Failed(why)) => assert!(why.contains("no desktop"), "{why}"),
            other => panic!("{other:?}"),
        }
    }
}
