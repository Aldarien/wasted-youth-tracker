//! Offline behaviour of the main loop (P3-10): the queue of unsent samples, the flush in order
//! with idempotency keys, and enforcement from the cache. Fakes only, no network. The CB ids
//! are in `docs/client-behavior.md` (section 8.5 for CB-100..109, section 8.6 for CB-130..).

use ed25519_dalek::SigningKey;
use serde_json::Value;
use wyt_core::protocol::AccountRef;
use wyt_core::signing::{NonceSource, RequestSigner};
use wyt_core::{Action, Clock as _, FakeClock};
use wyt_platform::{FakeDesktop, NoAddressBar};
use wyt_service::api::ApiClient;
use wyt_service::queue::{KeyGen, MemBlobStore, OfflineQueue, QueueLimits};
use wyt_service::runner::{FixedAccount, Runner};
use wyt_service::skew::SkewClock;
use wyt_service::transport::{HttpResponse, ScriptedTransport, TransportError};

const SID: &str = "S-1-5-21-1-2-3-1001";
const START: i64 = 1_767_225_600;
const GAME: &str = "Minecraft - Mozilla Firefox";

struct Nonces(u8);

impl NonceSource for Nonces {
    fn next_nonce(&mut self) -> Vec<u8> {
        self.0 = self.0.wrapping_add(1);
        vec![self.0; 16]
    }
}

#[derive(Default)]
struct SeqKeys(u32);

impl KeyGen for SeqKeys {
    fn new_key(&mut self) -> String {
        self.0 += 1;
        format!("batch-key-{:020}", self.0)
    }
}

fn ok(body: &str) -> Result<HttpResponse, TransportError> {
    Ok(HttpResponse::json(200, body))
}

fn down() -> Result<HttpResponse, TransportError> {
    Err(TransportError("connection refused".into()))
}

fn status(code: u16, body: &str) -> Result<HttpResponse, TransportError> {
    Ok(HttpResponse::json(code, body))
}

fn config_json(account: &str) -> String {
    format!(
        r#"{{"server_time":{START},"account":{{"status":"{account}"}},
            "settings":{{"sample_interval_seconds":15,"grace_period_seconds":30,
              "kill_after_seconds":10,"offline_grace_period_seconds":60,"warn_seconds":300}},
            "ignore_processes":[],"watch_processes":[]}}"#
    )
}

/// Answer for one sampled window that counts against limit 3.
fn rx_json(remaining: i64) -> String {
    format!(
        r#"{{"server_time":{START},"account":{{"status":"mapped"}},
            "limits":[{{"id":3,"name":"Games","locked":false,"remaining_seconds":{remaining},
              "total_seconds":3600,"current_slot":null,"next_slot":null}}],
            "windows":[{{"limit_ids":[3]}}]}}"#
    )
}

fn rx_untracked() -> String {
    format!(
        r#"{{"server_time":{START},"account":{{"status":"untracked"}},"limits":[],
            "windows":[{{"limit_ids":[]}}]}}"#
    )
}

const BATCH_OK: &str = r#"{"server_time":1767225600,"account":{"status":"mapped"},"limits":[],
    "windows":[],"batch":{"id":"x","accepted":3,"skipped":0,"duplicate":false}}"#;

fn desktop() -> FakeDesktop {
    let d = FakeDesktop::new();
    d.add_process(10, "firefox.exe");
    d.add_window(1, GAME, 10);
    d
}

fn account() -> FixedAccount {
    FixedAccount(Some(AccountRef {
        sid: SID.into(),
        name: "kevin".into(),
    }))
}

type TestRunner<'a> = Runner<'a, ScriptedTransport, FakeClock, Nonces>;

struct Stores {
    queue: MemBlobStore,
    cache: MemBlobStore,
}

impl Stores {
    fn new() -> Self {
        Self {
            queue: MemBlobStore::default(),
            cache: MemBlobStore::default(),
        }
    }
}

fn runner<'a>(
    script: Vec<Result<HttpResponse, TransportError>>,
    clock: &FakeClock,
    stores: &Stores,
    desktop: &'a FakeDesktop,
    accounts: &'a FixedAccount,
) -> TestRunner<'a> {
    let (skew_clock, handle) = SkewClock::new(clock.clone());
    let signer = RequestSigner::new(SigningKey::from_bytes(&[3; 32]), skew_clock, Nonces(0));
    let api = ApiClient::new(ScriptedTransport::new(script), signer, "", Some(7)).with_skew(handle);
    let queue = OfflineQueue::open(
        Box::new(stores.queue.clone()),
        Box::<SeqKeys>::default(),
        QueueLimits::default(),
    );
    Runner::new(api, clock.clone(), desktop, &NoAddressBar, accounts)
        .with_offline(queue, Box::new(stores.cache.clone()))
}

/// One 15 s iteration.
fn tick(r: &mut TestRunner<'_>, clock: &FakeClock) -> Vec<Action> {
    clock.advance(15);
    r.step()
}

fn rx_bodies(r: &TestRunner<'_>) -> Vec<Value> {
    r.api()
        .transport()
        .requests
        .iter()
        .filter(|q| q.path == "/v1/rx")
        .map(|q| serde_json::from_slice(&q.body).unwrap())
        .collect()
}

fn closes(actions: &[Action]) -> Vec<&Action> {
    actions
        .iter()
        .filter(|a| matches!(a, Action::Close { .. }))
        .collect()
}

#[test]
fn cb140_cb142_samples_taken_offline_are_sent_in_order_before_the_live_sample() {
    let clock = FakeClock::new(START);
    let (d, a, s) = (desktop(), account(), Stores::new());
    let script = vec![
        ok(&config_json("mapped")),
        ok(&rx_json(3000)), // t0: online
        down(),             // t0+15: sample queued
        down(),             // t0+30: flush attempt fails, sample queued
        down(),             // t0+45: same
        ok(BATCH_OK),       // t0+60: server is back: flush the batch keyed at t0+30...
        ok(BATCH_OK),       // ...and the sample queued after it
        ok(&rx_json(2900)), // ...then the live sample
    ];
    let mut r = runner(script, &clock, &s, &d, &a);
    r.step();
    for _ in 0..3 {
        tick(&mut r, &clock);
    }
    assert_eq!(r.queued_samples(), 3);
    tick(&mut r, &clock);
    assert_eq!(r.queued_samples(), 0);

    let bodies = rx_bodies(&r);
    // The batch that was in flight when the outage began keeps its key and its single sample
    // (CB-142); the samples queued after it follow in a second batch. Together: time order.
    let batches: Vec<&Value> = bodies
        .iter()
        .filter(|b| b.get("samples").is_some())
        .collect();
    let sent = &batches[batches.len() - 2..];
    let ts: Vec<i64> = sent
        .iter()
        .flat_map(|b| b["samples"].as_array().unwrap())
        .map(|s| s["ts"].as_i64().unwrap())
        .collect();
    assert_eq!(ts, [START + 15, START + 30, START + 45]);
    assert_ne!(sent[0]["idempotency_key"], sent[1]["idempotency_key"]);
    let batch = sent[0];
    assert!(batch.get("windows").is_none());
    assert_eq!(batch["account"]["sid"], SID);
    assert_eq!(batch["samples"][0]["windows"][0]["title"], GAME);
    // The live sample follows the batch and is a plain request.
    let last = bodies.last().unwrap();
    assert!(last.get("windows").is_some() && last.get("idempotency_key").is_none());
    let order: Vec<bool> = bodies.iter().map(|b| b.get("samples").is_some()).collect();
    assert!(order.ends_with(&[true, false]), "{order:?}");
}

#[test]
fn cb142_a_retried_batch_keeps_its_key_and_gets_a_fresh_signature() {
    let clock = FakeClock::new(START);
    let (d, a, s) = (desktop(), account(), Stores::new());
    let script = vec![
        ok(&config_json("mapped")),
        ok(&rx_json(3000)),
        down(), // queued
        down(), // batch, response lost
        ok(BATCH_OK),
        ok(BATCH_OK),
        ok(&rx_json(2900)),
    ];
    let mut r = runner(script, &clock, &s, &d, &a);
    r.step();
    tick(&mut r, &clock);
    tick(&mut r, &clock);
    tick(&mut r, &clock);
    let batches: Vec<&wyt_service::transport::HttpRequest> = r
        .api()
        .transport()
        .requests
        .iter()
        .filter(|q| q.path == "/v1/rx")
        .filter(|q| String::from_utf8_lossy(&q.body).contains("idempotency_key"))
        .collect();
    assert_eq!(batches.len(), 3);
    let key = |q: &wyt_service::transport::HttpRequest| {
        serde_json::from_slice::<Value>(&q.body).unwrap()["idempotency_key"].clone()
    };
    assert_eq!(key(batches[0]), key(batches[1]));
    assert_ne!(key(batches[1]), key(batches[2]));
    assert_ne!(
        batches[0].header("X-WYT-Nonce"),
        batches[1].header("X-WYT-Nonce")
    );
    assert_eq!(r.queued_samples(), 0);
}

#[test]
fn cb143_the_queue_and_the_key_survive_a_service_restart() {
    let clock = FakeClock::new(START);
    let (d, a, s) = (desktop(), account(), Stores::new());
    let mut first = runner(
        vec![
            ok(&config_json("mapped")),
            ok(&rx_json(3000)),
            down(),
            down(),
        ],
        &clock,
        &s,
        &d,
        &a,
    );
    first.step();
    tick(&mut first, &clock);
    tick(&mut first, &clock); // flush attempt: batch key assigned and saved, then lost
    let key_before = rx_bodies(&first)
        .iter()
        .find_map(|b| b.get("idempotency_key").cloned())
        .unwrap();
    drop(first);

    clock.advance(15);
    let mut second = runner(
        vec![
            ok(&config_json("mapped")),
            ok(BATCH_OK),
            ok(BATCH_OK),
            ok(&rx_json(2900)),
        ],
        &clock,
        &s,
        &d,
        &a,
    );
    assert_eq!(second.queued_samples(), 2);
    second.step();
    let key_after = rx_bodies(&second)
        .iter()
        .find_map(|b| b.get("idempotency_key").cloned())
        .unwrap();
    assert_eq!(key_before, key_after);
    assert_eq!(second.queued_samples(), 0);
}

#[test]
fn cb146_a_batch_the_server_refuses_for_good_is_dropped_not_retried_forever() {
    let clock = FakeClock::new(START);
    let (d, a, s) = (desktop(), account(), Stores::new());
    let skew = r#"{"error":{"code":"clock_skew","message":"x","details":{"server_time":1}}}"#;
    let script = vec![
        ok(&config_json("mapped")),
        ok(&rx_json(3000)),
        down(),
        status(400, skew),
        ok(&rx_json(2900)),
    ];
    let mut r = runner(script, &clock, &s, &d, &a);
    r.step();
    tick(&mut r, &clock);
    assert_eq!(r.queued_samples(), 1);
    tick(&mut r, &clock);
    assert_eq!(r.queued_samples(), 0);
    // The live sample was still sent, and the drop is reported to the server next time.
    assert!(rx_bodies(&r).last().unwrap().get("windows").is_some());
}

#[test]
fn a_server_error_on_the_batch_keeps_it_queued() {
    let clock = FakeClock::new(START);
    let (d, a, s) = (desktop(), account(), Stores::new());
    let script = vec![
        ok(&config_json("mapped")),
        ok(&rx_json(3000)),
        down(),
        status(503, r#"{"error":{"code":"unavailable","message":"x"}}"#),
    ];
    let mut r = runner(script, &clock, &s, &d, &a);
    r.step();
    tick(&mut r, &clock);
    tick(&mut r, &clock);
    assert_eq!(r.queued_samples(), 2);
}

#[test]
fn cb133_accounts_the_server_does_not_track_are_not_queued() {
    let clock = FakeClock::new(START);
    let (d, a, s) = (desktop(), account(), Stores::new());
    let mut r = runner(
        vec![
            ok(&config_json("untracked")),
            ok(&rx_untracked()),
            down(),
            down(),
        ],
        &clock,
        &s,
        &d,
        &a,
    );
    r.step();
    tick(&mut r, &clock);
    tick(&mut r, &clock);
    assert_eq!(r.queued_samples(), 0);
}

#[test]
fn cb132_a_limit_that_runs_out_while_offline_closes_the_window_with_its_title() {
    let clock = FakeClock::new(START);
    let (d, a, s) = (desktop(), account(), Stores::new());
    // 20 s left when the server was last reachable.
    let mut r = runner(
        vec![ok(&config_json("mapped")), ok(&rx_json(20))],
        &clock,
        &s,
        &d,
        &a,
    );
    r.step();
    let mut all = Vec::new();
    for _ in 0..8 {
        all.extend(tick(&mut r, &clock));
    }
    // 15 s offline: 5 s left; 30 s: used up -> doomed (CB-132), well inside the 60 s offline
    // grace period that would apply without a cache (CB-102).
    assert!(
        all.iter().any(|a| matches!(a, Action::AskClose(_))),
        "{all:?}"
    );
    let c = closes(&all);
    assert_eq!(c.len(), 1, "{all:?}");
    assert!(matches!(c[0], Action::Close { title, .. } if title == GAME));
    assert!(!all.contains(&Action::OfflineNotice));
}

#[test]
fn cb135_a_window_with_time_left_is_left_alone_however_long_the_outage_lasts() {
    let clock = FakeClock::new(START);
    let (d, a, s) = (desktop(), account(), Stores::new());
    let mut r = runner(
        vec![ok(&config_json("mapped")), ok(&rx_json(3600))],
        &clock,
        &s,
        &d,
        &a,
    );
    r.step();
    let mut all = Vec::new();
    for _ in 0..12 {
        all.extend(tick(&mut r, &clock)); // 180 s offline, three times the grace period
    }
    assert!(all.is_empty(), "{all:?}");
}

#[test]
fn cb134_a_window_the_cache_cannot_classify_is_doomed_after_the_offline_grace_period() {
    let clock = FakeClock::new(START);
    let (d, a, s) = (desktop(), account(), Stores::new());
    let mut r = runner(
        vec![ok(&config_json("mapped")), ok(&rx_json(3600))],
        &clock,
        &s,
        &d,
        &a,
    );
    r.step();
    d.add_process(11, "chrome.exe");
    d.add_window(2, "Something new - Chrome", 11);
    let mut all = Vec::new();
    for _ in 0..3 {
        all.extend(tick(&mut r, &clock)); // 45 s offline: still inside the grace period
    }
    assert!(all.is_empty(), "{all:?}");
    for _ in 0..2 {
        all.extend(tick(&mut r, &clock)); // 75 s
    }
    assert!(all.contains(&Action::OfflineNotice), "{all:?}");
    for _ in 0..4 {
        all.extend(tick(&mut r, &clock));
    }
    let c = closes(&all);
    assert_eq!(c.len(), 1, "{all:?}");
    assert!(matches!(c[0], Action::Close { id: 2, .. }));
}

#[test]
fn cb136_without_any_cached_answer_the_plain_offline_rule_applies() {
    let clock = FakeClock::new(START);
    let (d, a, s) = (desktop(), account(), Stores::new());
    // The server has never answered /rx: nothing to enforce from.
    let mut r = runner(vec![], &clock, &s, &d, &a);
    let mut all = r.step();
    for _ in 0..6 {
        all.extend(tick(&mut r, &clock));
    }
    assert!(all.contains(&Action::OfflineNotice), "{all:?}");
}

#[test]
fn cb109_cb137_when_the_server_returns_offline_dooms_are_cancelled_and_usage_resets() {
    let clock = FakeClock::new(START);
    let (d, a, s) = (desktop(), account(), Stores::new());
    let script = vec![
        ok(&config_json("mapped")),
        ok(&rx_json(20)),
        down(),
        down(),
        ok(BATCH_OK),
        ok(&rx_json(1000)),
    ];
    let mut r = runner(script, &clock, &s, &d, &a);
    r.step();
    tick(&mut r, &clock);
    let doomed = tick(&mut r, &clock);
    assert!(doomed.iter().any(|a| matches!(a, Action::AskClose(_))));
    // Back online with plenty of time: nothing is closed any more (CB-109).
    let mut all = tick(&mut r, &clock);
    for _ in 0..4 {
        clock.advance(1);
        all.extend(r.step());
    }
    assert!(closes(&all).is_empty(), "{all:?}");
}

#[test]
fn the_cache_survives_a_restart_so_a_reboot_during_an_outage_still_enforces() {
    let clock = FakeClock::new(START);
    let (d, a, s) = (desktop(), account(), Stores::new());
    let mut first = runner(
        vec![ok(&config_json("mapped")), ok(&rx_json(20))],
        &clock,
        &s,
        &d,
        &a,
    );
    first.step();
    first.flush_state();
    drop(first);

    clock.advance(15);
    let mut second = runner(vec![], &clock, &s, &d, &a);
    let mut all = second.step();
    all.extend(tick(&mut second, &clock));
    all.extend(tick(&mut second, &clock));
    assert!(
        all.iter().any(|a| matches!(a, Action::AskClose(_))),
        "{all:?}"
    );
}

#[test]
fn without_the_offline_feature_nothing_is_queued() {
    let clock = FakeClock::new(START);
    let (d, a) = (desktop(), account());
    let (skew_clock, handle) = SkewClock::new(clock.clone());
    let signer = RequestSigner::new(SigningKey::from_bytes(&[3; 32]), skew_clock, Nonces(0));
    let api = ApiClient::new(ScriptedTransport::new(vec![]), signer, "", Some(7)).with_skew(handle);
    let mut r = Runner::new(api, clock.clone(), &d, &NoAddressBar, &a);
    r.step();
    assert_eq!(r.queued_samples(), 0);
    assert_eq!(clock.now(), START);
}
