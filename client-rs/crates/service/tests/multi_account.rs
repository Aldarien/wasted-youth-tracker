//! Several Windows accounts on one PC at the same time (CB-310..CB-315): one enforcement state
//! and one `/v1/rx` per account, dialogs and closing only for the account concerned, untracked
//! accounts reported once, the default allowance of unassigned accounts, logon and logoff.
//! Fakes only: a server model that answers per SID, a fake desktop with one session per account,
//! the in-memory pipe and a fake clock.

use std::collections::BTreeMap;
use std::sync::{Arc, Mutex};

use serde_json::{json, Value};
use wyt_core::protocol::AccountRef;
use wyt_core::signing::{NonceSource, RequestSigner};
use wyt_core::{Action, Clock as _, FakeClock};
use wyt_ipc::{HelperMessage, ServiceMessage, WindowInfo};
use wyt_platform::{FakeDesktop, NoAddressBar};
use wyt_service::api::ApiClient;
use wyt_service::hub::{FixedSession, HelperHub};
use wyt_service::pipe::{FakeClient, FakePipeHandle, FakePipeServer, PeerIdentity};
use wyt_service::runner::{ActiveAccount, Runner, SharedAccounts};
use wyt_service::skew::SkewClock;
use wyt_service::transport::{HttpRequest, HttpResponse, Transport, TransportError};

const KID: &str = "S-1-5-21-1-2-3-1001";
const SIBLING: &str = "S-1-5-21-1-2-3-1002";
const GUEST: &str = "S-1-5-21-1-2-3-1003";
const PARENT: &str = "S-1-5-21-1-2-3-1000";
const START: i64 = 1_767_225_600;

struct Nonces(u8);

impl NonceSource for Nonces {
    fn next_nonce(&mut self) -> Vec<u8> {
        self.0 = self.0.wrapping_add(1);
        vec![self.0; 16]
    }
}

/// What the server knows about one account.
#[derive(Clone)]
struct Acct {
    status: &'static str,
    remaining: i64,
    default_daily: Option<i64>,
}

#[derive(Default)]
struct Model {
    accounts: BTreeMap<String, Acct>,
    /// `settings_version` of both answers; empty: a server that does not send one.
    version: String,
    /// (path, parsed body) of every request.
    log: Vec<(String, Value)>,
}

impl Model {
    fn rx_for(&self, sid: &str) -> Vec<&Value> {
        self.log
            .iter()
            .filter(|(p, b)| p == "/v1/rx" && b["account"]["sid"] == sid)
            .map(|(_, b)| b)
            .collect()
    }

    fn configs_for(&self, sid: &str) -> usize {
        self.log
            .iter()
            .filter(|(p, _)| p == &format!("/v1/config?sid={sid}"))
            .count()
    }
}

struct FakeServer {
    model: Arc<Mutex<Model>>,
    clock: FakeClock,
}

fn json_ok(v: &Value) -> Result<HttpResponse, TransportError> {
    Ok(HttpResponse::json(200, &v.to_string()))
}

impl Transport for FakeServer {
    fn send(&mut self, req: &HttpRequest) -> Result<HttpResponse, TransportError> {
        let body: Value = serde_json::from_slice(&req.body).unwrap_or(Value::Null);
        let mut m = self.model.lock().unwrap();
        m.log.push((req.path.clone(), body.clone()));
        let now = self.clock.now();
        let settings = json!({"sample_interval_seconds":15,"grace_period_seconds":30,
            "kill_after_seconds":10,"offline_grace_period_seconds":60,"warn_seconds":300});
        if let Some(sid) = req.path.strip_prefix("/v1/config?sid=") {
            let a = m.accounts.get(sid).cloned().unwrap_or(Acct {
                status: "unassigned",
                remaining: 0,
                default_daily: Some(1800),
            });
            let mut account = json!({"status": a.status});
            if a.status == "unassigned" {
                account["default_limit"] = json!({"daily_seconds": a.default_daily});
            }
            let mut config = json!({"server_time": now, "account": account,
                "settings": settings, "ignore_processes": [], "watch_processes": []});
            if !m.version.is_empty() {
                config["settings_version"] = json!(m.version);
            }
            return json_ok(&config);
        }
        let sid = body["account"]["sid"].as_str().unwrap_or("").to_owned();
        let a = m.accounts.get(&sid).cloned().unwrap_or(Acct {
            status: "unassigned",
            remaining: 0,
            default_daily: Some(1800),
        });
        let n = body["windows"].as_array().map_or(0, Vec::len);
        let (limits, ids) = if a.status == "mapped" {
            (
                json!([{"id":3,"name":"Games","locked":false,"remaining_seconds":a.remaining,
                    "total_seconds":3600,"current_slot":null,"next_slot":null}]),
                json!([3]),
            )
        } else {
            (json!([]), json!([]))
        };
        let mut answer = json!({"server_time": now, "account": {"status": a.status},
            "limits": limits, "windows": (0..n).map(|_| json!({"limit_ids": ids})).collect::<Vec<_>>()});
        if !m.version.is_empty() {
            answer["settings_version"] = json!(m.version);
        }
        json_ok(&answer)
    }
}

struct World {
    clock: FakeClock,
    model: Arc<Mutex<Model>>,
}

impl World {
    fn new(accounts: &[(&str, Acct)]) -> Self {
        let model = Model {
            accounts: accounts
                .iter()
                .map(|(sid, a)| ((*sid).to_owned(), a.clone()))
                .collect(),
            ..Model::default()
        };
        Self {
            clock: FakeClock::new(START),
            model: Arc::new(Mutex::new(model)),
        }
    }

    fn api(&self) -> ApiClient<FakeServer, SkewClock<FakeClock>, Nonces> {
        let (skew_clock, handle) = SkewClock::new(self.clock.clone());
        let signer = RequestSigner::new(
            ed25519_dalek::SigningKey::from_bytes(&[7; 32]),
            skew_clock,
            Nonces(0),
        );
        ApiClient::new(
            FakeServer {
                model: Arc::clone(&self.model),
                clock: self.clock.clone(),
            },
            signer,
            "",
            Some(7),
        )
        .with_skew(handle)
    }

    fn model(&self) -> std::sync::MutexGuard<'_, Model> {
        self.model.lock().unwrap()
    }
}

fn mapped(remaining: i64) -> Acct {
    Acct {
        status: "mapped",
        remaining,
        default_daily: None,
    }
}

fn acct(sid: &str, name: &str) -> AccountRef {
    AccountRef {
        sid: sid.into(),
        name: name.into(),
    }
}

fn active(sid: &str, name: &str, session: u32) -> ActiveAccount {
    ActiveAccount {
        account: acct(sid, name),
        sessions: vec![session],
        connected: true,
    }
}

/// A desktop with a game window in each of the given sessions (window id = session).
fn desktop(sessions: &[u32]) -> FakeDesktop {
    let d = FakeDesktop::new();
    for &s in sessions {
        d.add_process(10 + s, "game.exe");
        d.add_window_in_session(u64::from(s), "Super Game", 10 + s, s);
    }
    d
}

fn run<T: Transport>(r: &mut Runner<'_, T, FakeClock, Nonces>, seconds: usize, clock: &FakeClock) {
    for _ in 0..seconds {
        r.step();
        clock.advance(1);
    }
}

fn pipe_hub() -> (HelperHub<FakePipeServer>, FakePipeHandle) {
    let (server, handle) = FakePipeServer::new();
    (
        HelperHub::new(server, Box::new(FixedSession(Some(1)))),
        handle,
    )
}

fn helper(pipe: &FakePipeHandle, session: u32, sid: &str, name: &str) -> FakeClient {
    let c = pipe.connect(PeerIdentity {
        session,
        account: acct(sid, name),
        pid: 90 + session,
    });
    c.send(HelperMessage::Hello {
        pid: 1,
        session,
        account: None,
    });
    // What this account's helper sees in its session (see `desktop`: window id = session).
    c.auto_list_windows(vec![WindowInfo {
        id: u64::from(session),
        title: "Super Game".into(),
        process: "game.exe".into(),
        url: None,
        path: None,
    }]);
    c
}

#[test]
fn a_changed_settings_version_fetches_the_configuration_at_the_next_report() {
    let w = World::new(&[(KID, mapped(3600))]);
    w.model().version = "one".into();
    let accounts = SharedAccounts::default();
    accounts.set(vec![active(KID, "kid", 1)]);
    let d = desktop(&[1]);
    let mut r = Runner::new(w.api(), w.clock.clone(), &d, &NoAddressBar, &accounts);
    run(&mut r, 60, &w.clock);
    assert_eq!(w.model().configs_for(KID), 1, "unchanged: no refetch");
    w.model().version = "two".into();
    run(&mut r, 20, &w.clock);
    assert_eq!(w.model().configs_for(KID), 2);
    run(&mut r, 60, &w.clock);
    assert_eq!(w.model().configs_for(KID), 2, "once is enough");
}

#[test]
fn cb310_two_accounts_have_separate_limits_requests_and_dialogs() {
    // The kid's limit is used up, the sibling's is not: both play the same game at once.
    let w = World::new(&[(KID, mapped(0)), (SIBLING, mapped(3600))]);
    let (hub, pipe) = pipe_hub();
    let kid = helper(&pipe, 1, KID, "kid");
    let sibling = helper(&pipe, 2, SIBLING, "sibling");
    let d = desktop(&[1, 2]);
    let mut r = Runner::new(w.api(), w.clock.clone(), &d, &NoAddressBar, &hub).with_ui(&hub);

    run(&mut r, 50, &w.clock);

    let m = w.model();
    // One rx per account per interval, each with its own windows and the verified SID.
    assert_eq!(m.rx_for(KID).len(), m.rx_for(SIBLING).len());
    assert!(m.rx_for(KID).len() >= 3);
    assert_eq!(m.rx_for(KID)[0]["windows"].as_array().unwrap().len(), 1);
    drop(m);

    let kid_msgs = kid.received_dialogs();
    assert!(
        kid_msgs
            .iter()
            .any(|m| matches!(m, ServiceMessage::ShowTimeUp { .. })),
        "{kid_msgs:?}"
    );
    assert!(
        kid_msgs
            .iter()
            .any(|m| matches!(m, ServiceMessage::CloseWindow { hwnd: 1, .. })),
        "{kid_msgs:?}"
    );
    // The sibling had time left: nothing was shown or closed on its desktop.
    assert_eq!(sibling.received_dialogs(), vec![ServiceMessage::Ack]);
    assert!(d.closed().is_empty(), "closing went through the helper");
    assert_eq!(r.tracked_sids(), vec![KID.to_owned(), SIBLING.to_owned()]);
}

#[test]
fn cb311_a_window_of_another_account_is_never_reported_for_this_one() {
    let w = World::new(&[(KID, mapped(3600)), (SIBLING, mapped(3600))]);
    let d = FakeDesktop::new();
    d.add_process(11, "game.exe");
    d.add_window_in_session(1, "Kid Game", 11, 1);
    d.add_process(12, "chat.exe");
    d.add_window_in_session(2, "Sibling Chat", 12, 2);
    let accounts = SharedAccounts::default();
    accounts.set(vec![active(KID, "kid", 1), active(SIBLING, "sibling", 2)]);
    let mut r = Runner::new(w.api(), w.clock.clone(), &d, &NoAddressBar, &accounts);
    run(&mut r, 2, &w.clock);

    let m = w.model();
    assert_eq!(m.rx_for(KID)[0]["windows"][0]["title"], "Kid Game");
    assert_eq!(m.rx_for(KID)[0]["windows"].as_array().unwrap().len(), 1);
    assert_eq!(m.rx_for(SIBLING)[0]["windows"][0]["title"], "Sibling Chat");
    assert_eq!(m.rx_for(SIBLING)[0]["windows"].as_array().unwrap().len(), 1);
}

#[test]
fn cb300_an_unassigned_account_gets_the_default_allowance_and_is_closed_when_it_is_used_up() {
    // 60 s a day for the guest; the server records nothing and sends no limits.
    let w = World::new(&[(
        GUEST,
        Acct {
            status: "unassigned",
            remaining: 0,
            default_daily: Some(60),
        },
    )]);
    let (hub, pipe) = pipe_hub();
    let guest = helper(&pipe, 1, GUEST, "guest");
    let d = desktop(&[1]);
    let mut r = Runner::new(w.api(), w.clock.clone(), &d, &NoAddressBar, &hub).with_ui(&hub);

    run(&mut r, 40, &w.clock);
    assert!(
        !guest
            .received_dialogs()
            .iter()
            .any(|m| matches!(m, ServiceMessage::ShowTimeUp { .. })),
        "still within the allowance after 40 s"
    );
    run(&mut r, 60, &w.clock);
    let got = guest.received_dialogs();
    assert!(
        got.iter()
            .any(|m| matches!(m, ServiceMessage::ShowTimeUp { rows, .. } if rows[0].title == "Super Game")),
        "{got:?}"
    );
    assert!(
        got.iter()
            .any(|m| matches!(m, ServiceMessage::CloseWindow { hwnd: 1, .. })),
        "{got:?}"
    );
}

#[test]
fn cb300_the_allowance_is_per_account_and_a_zero_allowance_means_no_time() {
    let none = Acct {
        status: "unassigned",
        remaining: 0,
        default_daily: Some(0),
    };
    let plenty = Acct {
        status: "unassigned",
        remaining: 0,
        default_daily: Some(100_000),
    };
    let w = World::new(&[(GUEST, none), (SIBLING, plenty)]);
    let (hub, pipe) = pipe_hub();
    let guest = helper(&pipe, 1, GUEST, "guest");
    let sibling = helper(&pipe, 2, SIBLING, "sibling");
    let d = desktop(&[1, 2]);
    let mut r = Runner::new(w.api(), w.clock.clone(), &d, &NoAddressBar, &hub).with_ui(&hub);
    run(&mut r, 50, &w.clock);
    assert!(guest
        .received_dialogs()
        .iter()
        .any(|m| matches!(m, ServiceMessage::CloseWindow { .. })));
    assert_eq!(sibling.received_dialogs(), vec![ServiceMessage::Ack]);
}

#[test]
fn cb304_an_untracked_account_is_reported_once_and_never_closed() {
    let w = World::new(&[
        (
            PARENT,
            Acct {
                status: "untracked",
                remaining: 0,
                default_daily: None,
            },
        ),
        (KID, mapped(0)),
    ]);
    let (hub, pipe) = pipe_hub();
    let parent = helper(&pipe, 1, PARENT, "parent");
    let kid = helper(&pipe, 2, KID, "kid");
    let d = desktop(&[1, 2]);
    let mut r = Runner::new(w.api(), w.clock.clone(), &d, &NoAddressBar, &hub).with_ui(&hub);
    run(&mut r, 120, &w.clock);

    let m = w.model();
    assert_eq!(m.rx_for(PARENT).len(), 1, "reported exactly once");
    assert!(m.rx_for(KID).len() > 3, "the child keeps being sampled");
    drop(m);
    assert_eq!(parent.received_dialogs(), vec![ServiceMessage::Ack]);
    assert!(kid
        .received_dialogs()
        .iter()
        .any(|m| matches!(m, ServiceMessage::CloseWindow { .. })));
}

#[test]
fn cb305_a_parent_decision_is_picked_up_with_the_next_config_refresh() {
    let w = World::new(&[(
        GUEST,
        Acct {
            status: "unassigned",
            remaining: 0,
            default_daily: Some(100_000),
        },
    )]);
    let d = desktop(&[1]);
    let accounts = SharedAccounts::default();
    accounts.set(vec![active(GUEST, "guest", 1)]);
    let mut r = Runner::new(w.api(), w.clock.clone(), &d, &NoAddressBar, &accounts);
    run(&mut r, 20, &w.clock);
    // The parent assigns the account to a child whose time is up.
    w.model().accounts.insert(GUEST.to_owned(), mapped(0));
    let mut closed = false;
    for _ in 0..60 {
        closed |= r
            .step()
            .iter()
            .any(|a| matches!(a, Action::AskClose(_) | Action::Close { .. }));
        w.clock.advance(1);
    }
    assert!(closed, "the assigned child's limit applies at once");
    // The status in the rx answer made the loop fetch the settings again right away.
    assert!(w.model().configs_for(GUEST) >= 2);
}

#[test]
fn cb313_accounts_appear_and_disappear_with_logon_and_logoff() {
    let w = World::new(&[(KID, mapped(3600)), (SIBLING, mapped(3600))]);
    let d = desktop(&[1, 2]);
    let accounts = SharedAccounts::default();
    let mut r = Runner::new(w.api(), w.clock.clone(), &d, &NoAddressBar, &accounts);
    run(&mut r, 3, &w.clock);
    assert!(r.tracked_sids().is_empty());
    assert!(w.model().log.is_empty(), "nobody logged on: nothing sent");

    accounts.set(vec![active(KID, "kid", 1)]);
    run(&mut r, 3, &w.clock);
    assert_eq!(r.tracked_sids(), vec![KID.to_owned()]);

    // Fast user switching: the sibling logs on while the kid stays logged on.
    accounts.set(vec![active(KID, "kid", 1), active(SIBLING, "sibling", 2)]);
    run(&mut r, 20, &w.clock);
    assert_eq!(r.tracked_sids(), vec![KID.to_owned(), SIBLING.to_owned()]);
    assert_eq!(
        w.model().configs_for(SIBLING),
        1,
        "new account: config first"
    );
    assert!(!w.model().rx_for(SIBLING).is_empty());

    // The kid logs off: no more requests for it, the sibling goes on.
    accounts.set(vec![active(SIBLING, "sibling", 2)]);
    run(&mut r, 1, &w.clock);
    let kid_before = w.model().rx_for(KID).len();
    let sib_before = w.model().rx_for(SIBLING).len();
    run(&mut r, 40, &w.clock);
    assert_eq!(r.tracked_sids(), vec![SIBLING.to_owned()]);
    assert_eq!(w.model().rx_for(KID).len(), kid_before);
    assert!(w.model().rx_for(SIBLING).len() > sib_before);
}

#[test]
fn cb312_a_disconnected_account_is_followed_only_while_it_has_windows() {
    let w = World::new(&[(KID, mapped(3600))]);
    let d = desktop(&[1]);
    let accounts = SharedAccounts::default();
    let mut disconnected = active(KID, "kid", 1);
    disconnected.connected = false;
    accounts.set(vec![disconnected]);
    let mut r = Runner::new(w.api(), w.clock.clone(), &d, &NoAddressBar, &accounts);

    // The kid's browser still runs in the disconnected session: sampled as usual.
    run(&mut r, 40, &w.clock);
    let with_window = w.model().rx_for(KID).len();
    assert!(with_window >= 3);

    // The programs are closed: nothing left to report, so nothing is sent.
    let empty = FakeDesktop::new();
    let mut r2 = Runner::new(w.api(), w.clock.clone(), &empty, &NoAddressBar, &accounts);
    run(&mut r2, 60, &w.clock);
    let after = w.model().rx_for(KID).len();
    assert_eq!(
        after - with_window,
        1,
        "only the very first report of a new process"
    );
}

#[test]
fn cb314_the_offline_queue_keeps_the_samples_of_each_account_apart() {
    // The server is down for a while: both accounts queue; after it is back, each account's
    // samples arrive in a batch of its own (`docs/api/v1.md`: a batch names one account).
    use wyt_service::queue::{MemBlobStore, OfflineQueue, QueueLimits};

    struct Switch {
        inner: FakeServer,
        up: Arc<Mutex<bool>>,
    }
    impl Transport for Switch {
        fn send(&mut self, req: &HttpRequest) -> Result<HttpResponse, TransportError> {
            if *self.up.lock().unwrap() {
                self.inner.send(req)
            } else {
                Err(TransportError("connection refused".into()))
            }
        }
    }

    let w = World::new(&[(KID, mapped(3600)), (SIBLING, mapped(3600))]);
    let up = Arc::new(Mutex::new(true));
    let (skew_clock, handle) = SkewClock::new(w.clock.clone());
    let signer = RequestSigner::new(
        ed25519_dalek::SigningKey::from_bytes(&[7; 32]),
        skew_clock,
        Nonces(0),
    );
    let api = ApiClient::new(
        Switch {
            inner: FakeServer {
                model: Arc::clone(&w.model),
                clock: w.clock.clone(),
            },
            up: Arc::clone(&up),
        },
        signer,
        "",
        Some(7),
    )
    .with_skew(handle);
    let d = desktop(&[1, 2]);
    let accounts = SharedAccounts::default();
    accounts.set(vec![active(KID, "kid", 1), active(SIBLING, "sibling", 2)]);
    let queue = OfflineQueue::open(
        Box::new(MemBlobStore::default()),
        Box::new(wyt_service::queue::OsKeyGen),
        QueueLimits::default(),
    );
    let mut r = Runner::new(api, w.clock.clone(), &d, &NoAddressBar, &accounts)
        .with_offline(queue, Box::new(MemBlobStore::default()));

    run(&mut r, 20, &w.clock); // online: config + rx for both
    *up.lock().unwrap() = false;
    run(&mut r, 60, &w.clock);
    let queued = r.queued_samples();
    assert!(queued >= 6, "queued {queued}");
    *up.lock().unwrap() = true;
    run(&mut r, 20, &w.clock);
    assert_eq!(r.queued_samples(), 0);

    let m = w.model();
    let batches: Vec<&Value> = m
        .log
        .iter()
        .filter(|(p, b)| p == "/v1/rx" && b.get("samples").is_some())
        .map(|(_, b)| b)
        .collect();
    // A batch that failed while the server was down keeps its samples and key (CB-213), so the
    // number of batches depends on timing; what matters: nothing is lost or mixed up.
    let total = |sid: &str| -> usize {
        batches
            .iter()
            .filter(|b| b["account"]["sid"] == sid)
            .map(|b| b["samples"].as_array().unwrap().len())
            .sum()
    };
    assert_eq!(total(KID), total(SIBLING), "same samples for each account");
    assert_eq!(total(KID) + total(SIBLING), queued);
}
