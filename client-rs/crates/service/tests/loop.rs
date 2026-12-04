//! Integration tests of the main loop with fakes only: scripted transport, fake desktop, fake
//! clock. No network, no Windows. Signatures are checked against the shared fixture
//! `docs/api/fixtures/signature-vectors.json` (the same file the server tests use).

use base64::engine::general_purpose::URL_SAFE_NO_PAD;
use base64::Engine;
use ed25519_dalek::SigningKey;
use serde_json::Value;
use wyt_core::protocol::AccountRef;
use wyt_core::signing::{NonceSource, RequestSigner};
use wyt_core::{Action, FakeClock};
use wyt_platform::{AddressBarSource, FakeDesktop};
use wyt_service::api::ApiClient;
use wyt_service::runner::{FixedAccount, Runner, Sleeper};
use wyt_service::skew::SkewClock;
use wyt_service::transport::{HttpResponse, ScriptedTransport, TransportError};

const VECTORS: &str = include_str!("../../../../docs/api/fixtures/signature-vectors.json");
const SID: &str = "S-1-5-21-1-2-3-1001";

fn fixture() -> Value {
    serde_json::from_str(VECTORS).unwrap()
}

fn vector(name: &str) -> Value {
    fixture()["vectors"]
        .as_array()
        .unwrap()
        .iter()
        .find(|v| v["name"] == name)
        .unwrap()
        .clone()
}

fn fixture_key() -> SigningKey {
    let seed = URL_SAFE_NO_PAD
        .decode(fixture()["keypair"]["seed"].as_str().unwrap())
        .unwrap();
    SigningKey::from_bytes(&seed.try_into().unwrap())
}

/// Hands out the given raw nonces in order, then random-looking counters.
struct Nonces(Vec<Vec<u8>>);

impl NonceSource for Nonces {
    fn next_nonce(&mut self) -> Vec<u8> {
        if self.0.len() > 1 {
            self.0.remove(0)
        } else {
            let n = self.0[0].clone();
            self.0[0][0] = self.0[0][0].wrapping_add(1);
            n
        }
    }
}

fn nonce_of(v: &Value) -> Vec<u8> {
    URL_SAFE_NO_PAD
        .decode(v["nonce"].as_str().unwrap())
        .unwrap()
}

struct Bars;

impl AddressBarSource for Bars {
    fn address(&self, _: u64) -> Option<String> {
        Some("https://www.youtube.com/watch?v=1".into())
    }
}

/// Sleeps by advancing the fake clock; stops after `ticks` calls.
struct FakeSleeper {
    clock: FakeClock,
    left: std::cell::Cell<u32>,
}

impl Sleeper for FakeSleeper {
    fn sleep(&self, seconds: u64) -> bool {
        self.clock.advance(i64::try_from(seconds).unwrap());
        let left = self.left.get().saturating_sub(1);
        self.left.set(left);
        left > 0
    }
}

fn ok(body: &str) -> Result<HttpResponse, TransportError> {
    Ok(HttpResponse::json(200, body))
}

fn config_json(interval: i64) -> String {
    format!(
        r#"{{"server_time":1767225600,"account":{{"status":"mapped"}},
            "settings":{{"sample_interval_seconds":{interval},"grace_period_seconds":30,
              "kill_after_seconds":10,"offline_grace_period_seconds":60,"warn_seconds":300}},
            "ignore_processes":[],"watch_processes":[]}}"#
    )
}

#[test]
fn an_account_that_is_not_tracked_gets_the_update_offer_with_its_config() {
    let clock = FakeClock::new(1_767_225_600);
    let (d, a) = (desktop(), account());
    let offers = Offers::default();
    let plain = config_json(15).replacen("mapped", "untracked", 1);
    let with_offer = plain.replacen(
        '{',
        r#"{"update":{"version":"9.0.0","size":3,"sha256":"ab"},"#,
        1,
    );
    // The account reports once; the approval comes after that.
    let script = vec![ok(&plain), ok(&rx_json(1500, 1)), ok(&with_offer)];
    let mut r = runner(script, &clock, vec![vec![5; 16]], &d, &a).with_updates(&offers);

    r.step();
    assert!(offers.0.borrow().is_empty(), "no offer, nothing to do");
    clock.advance(wyt_service::runner::CONFIG_REFRESH_SECONDS);
    r.step();

    assert_eq!(*offers.0.borrow(), ["9.0.0"]);
}

/// `/rx` answer with one limit that applies to the first window.
fn rx_json(remaining: i64, windows: usize) -> String {
    let entries: Vec<String> = (0..windows)
        .map(|i| {
            if i == 0 {
                r#"{"limit_ids":[3]}"#.to_owned()
            } else {
                r#"{"limit_ids":[]}"#.to_owned()
            }
        })
        .collect();
    format!(
        r#"{{"server_time":1767225600,"account":{{"status":"mapped"}},
            "limits":[{{"id":3,"name":"Games","locked":false,"remaining_seconds":{remaining},
              "total_seconds":3600,"current_slot":null,"next_slot":null}}],
            "windows":[{}]}}"#,
        entries.join(",")
    )
}

fn desktop() -> FakeDesktop {
    let d = FakeDesktop::new();
    d.add_process(10, "firefox.exe");
    d.add_window(1, "YouTube - Mozilla Firefox", 10);
    d
}

fn account() -> FixedAccount {
    FixedAccount(Some(AccountRef {
        sid: SID.into(),
        name: "kevin".into(),
    }))
}

type TestRunner<'a> = Runner<'a, ScriptedTransport, FakeClock, Nonces>;

fn runner<'a>(
    script: Vec<Result<HttpResponse, TransportError>>,
    clock: &FakeClock,
    nonces: Vec<Vec<u8>>,
    desktop: &'a FakeDesktop,
    accounts: &'a FixedAccount,
) -> TestRunner<'a> {
    let (skew_clock, handle) = SkewClock::new(clock.clone());
    let signer = RequestSigner::new(fixture_key(), skew_clock, Nonces(nonces));
    let api = ApiClient::new(ScriptedTransport::new(script), signer, "", Some(7)).with_skew(handle);
    Runner::new(api, clock.clone(), desktop, &Bars, accounts)
}

fn run_for(r: &mut TestRunner<'_>, clock: &FakeClock, seconds: u32) -> Vec<(i64, Action)> {
    let mut all = Vec::new();
    for _ in 0..seconds {
        let t = clock.now();
        all.extend(r.step().into_iter().map(|a| (t, a)));
        clock.advance(1);
    }
    all
}

use wyt_core::Clock as _;

#[test]
fn first_iteration_signs_config_and_rx_exactly_like_the_fixture() {
    let clock = FakeClock::new(1_767_225_600);
    let (cfg, rx) = (vector("config_get_query"), vector("rx_post"));
    let (d, a) = (desktop(), account());
    let mut r = runner(
        vec![ok(&config_json(15)), ok(&rx_json(1500, 1))],
        &clock,
        vec![nonce_of(&cfg), nonce_of(&rx)],
        &d,
        &a,
    );
    r.step();

    let reqs = &r.api().transport().requests;
    assert_eq!(reqs.len(), 2);

    let c = &reqs[0];
    assert_eq!(
        (c.method, c.path.as_str()),
        ("GET", cfg["path"].as_str().unwrap())
    );
    assert_eq!(c.header("X-WYT-Device"), Some("7"));
    assert_eq!(c.header("X-WYT-Timestamp"), cfg["timestamp"].as_str());
    assert_eq!(c.header("X-WYT-Nonce"), cfg["nonce"].as_str());
    assert_eq!(c.header("X-WYT-Signature"), cfg["signature"].as_str());

    let p = &reqs[1];
    assert_eq!((p.method, p.path.as_str()), ("POST", "/v1/rx"));
    assert_eq!(p.body, rx["body"].as_str().unwrap().as_bytes());
    assert_eq!(p.header("X-WYT-Signature"), rx["signature"].as_str());
    assert_eq!(p.header("Content-Type"), Some("application/json"));
}

#[test]
fn loop_samples_once_per_interval_and_refreshes_config_rarely() {
    let clock = FakeClock::new(1_767_225_600);
    let (d, a) = (desktop(), account());
    let mut script = vec![ok(&config_json(15))];
    script.extend((0..3).map(|_| ok(&rx_json(1500, 1))));
    let mut r = runner(script, &clock, vec![vec![5; 16]], &d, &a);
    let sleeper = FakeSleeper {
        clock: clock.clone(),
        left: std::cell::Cell::new(40),
    };
    r.run(&sleeper);

    let paths: Vec<&str> = r
        .api()
        .transport()
        .requests
        .iter()
        .map(|q| q.path.as_str())
        .collect();
    // t=0 config + rx, rx at 15 and 30; 40 steps cover t=0..39.
    assert_eq!(
        paths.iter().filter(|p| p.starts_with("/v1/config")).count(),
        1
    );
    assert_eq!(paths.iter().filter(|p| **p == "/v1/rx").count(), 3);
    // Every request used a fresh nonce.
    let mut nonces: Vec<_> = r
        .api()
        .transport()
        .requests
        .iter()
        .map(|q| q.header("X-WYT-Nonce").unwrap().to_owned())
        .collect();
    nonces.sort();
    nonces.dedup();
    assert_eq!(nonces.len(), 4);
}

#[test]
fn server_interval_setting_changes_the_cadence() {
    let clock = FakeClock::new(1_767_225_600);
    let (d, a) = (desktop(), account());
    let mut script = vec![ok(&config_json(5))];
    script.extend((0..4).map(|_| ok(&rx_json(1500, 1))));
    let mut r = runner(script, &clock, vec![vec![5; 16]], &d, &a);
    run_for(&mut r, &clock, 16);
    assert_eq!(r.config().sample_interval_seconds, 5);
    let rx = r
        .api()
        .transport()
        .requests
        .iter()
        .filter(|q| q.path == "/v1/rx")
        .count();
    assert_eq!(rx, 4); // t = 0, 5, 10, 15
}

#[test]
fn time_up_dooms_closes_after_grace_then_kills_a_stubborn_window() {
    let clock = FakeClock::new(1_767_225_600);
    let (d, a) = (desktop(), account());
    d.set_stubborn(true);
    let mut script = vec![ok(&config_json(15))];
    script.extend((0..3).map(|_| ok(&rx_json(0, 1))));
    let mut r = runner(script, &clock, vec![vec![5; 16]], &d, &a);
    let actions = run_for(&mut r, &clock, 45);

    let at = |pred: &dyn Fn(&Action) -> bool| {
        actions
            .iter()
            .find(|(_, a)| pred(a))
            .map(|(t, _)| t - 1_767_225_600)
    };
    assert_eq!(at(&|a| matches!(a, Action::AskClose(_))), Some(0));
    assert_eq!(at(&|a| matches!(a, Action::Close { .. })), Some(30)); // grace period
    assert_eq!(at(&|a| matches!(a, Action::Kill { .. })), Some(40)); // + kill_after
    assert_eq!(d.closed(), vec![1]); // WM_CLOSE was posted (the window ignored it)
    assert_eq!(d.killed(), vec![10]);
}

#[test]
fn time_left_means_no_enforcement() {
    let clock = FakeClock::new(1_767_225_600);
    let (d, a) = (desktop(), account());
    let mut script = vec![ok(&config_json(15))];
    script.extend((0..3).map(|_| ok(&rx_json(1500, 1))));
    let mut r = runner(script, &clock, vec![vec![5; 16]], &d, &a);
    let actions = run_for(&mut r, &clock, 60);
    assert!(actions.is_empty(), "{actions:?}");
    assert!(d.closed().is_empty() && d.killed().is_empty());
}

#[test]
fn failures_are_reported_in_last_error_and_cleared_after_success() {
    let clock = FakeClock::new(1_767_225_600);
    let (d, a) = (desktop(), account());
    let script = vec![
        ok(&config_json(15)),
        Err(TransportError("connection reset".into())),
        ok(&rx_json(1500, 1)),
        ok(&rx_json(1500, 1)),
    ];
    let mut r = runner(script, &clock, vec![vec![5; 16]], &d, &a);
    run_for(&mut r, &clock, 40);
    let bodies: Vec<Value> = r
        .api()
        .transport()
        .requests
        .iter()
        .filter(|q| q.path == "/v1/rx")
        .map(|q| serde_json::from_slice(&q.body).unwrap())
        .collect();
    assert_eq!(bodies.len(), 3);
    assert_eq!(bodies[0]["last_error"], "");
    assert!(bodies[1]["last_error"]
        .as_str()
        .unwrap()
        .contains("connection reset"));
    assert_eq!(bodies[2]["last_error"], "");
}

#[test]
fn server_outage_dooms_everything_only_after_two_failures_and_the_grace_period() {
    let clock = FakeClock::new(1_767_225_600);
    let (d, a) = (desktop(), account());
    // Config and the first sample succeed; then the server vanishes (script runs dry).
    let script = vec![ok(&config_json(15)), ok(&rx_json(1500, 1))];
    let mut r = runner(script, &clock, vec![vec![5; 16]], &d, &a);
    let actions = run_for(&mut r, &clock, 120);
    let notice = actions
        .iter()
        .find(|(_, a)| *a == Action::OfflineNotice)
        .map(|(t, _)| t - 1_767_225_600);
    // Failures at 15, 30, 45, 60 are inside the 60 s grace window (CB-101); 75 is not.
    assert_eq!(notice, Some(75));
}

#[test]
fn rejections_such_as_a_revoked_device_count_like_any_failed_request() {
    let clock = FakeClock::new(1_767_225_600);
    let (d, a) = (desktop(), account());
    let revoked = || {
        Ok(HttpResponse::json(
            401,
            r#"{"error":{"code":"device_revoked","message":"revoked"}}"#,
        ))
    };
    let mut script = vec![ok(&config_json(15))];
    script.extend((0..8).map(|_| revoked()));
    let mut r = runner(script, &clock, vec![vec![5; 16]], &d, &a);
    let actions = run_for(&mut r, &clock, 100);
    assert!(actions.iter().any(|(_, a)| *a == Action::OfflineNotice));
}

#[test]
fn rate_limit_retry_after_delays_the_next_sample() {
    let clock = FakeClock::new(1_767_225_600);
    let (d, a) = (desktop(), account());
    let mut limited =
        HttpResponse::json(429, r#"{"error":{"code":"rate_limited","message":"slow"}}"#);
    limited.retry_after_seconds = Some(45);
    let script = vec![ok(&config_json(15)), Ok(limited), ok(&rx_json(1500, 1))];
    let mut r = runner(script, &clock, vec![vec![5; 16]], &d, &a);
    run_for(&mut r, &clock, 50);
    let rx = r
        .api()
        .transport()
        .requests
        .iter()
        .filter(|q| q.path == "/v1/rx")
        .count();
    assert_eq!(rx, 2); // t=0 (429), then t=45 rather than t=15
}

#[test]
fn no_interactive_account_means_no_requests() {
    let clock = FakeClock::new(1_767_225_600);
    let d = desktop();
    let nobody = FixedAccount(None);
    let mut r = runner(vec![], &clock, vec![vec![5; 16]], &d, &nobody);
    run_for(&mut r, &clock, 20);
    assert!(r.api().transport().requests.is_empty());
}

#[test]
fn clock_skew_is_corrected_from_the_servers_answer() {
    let clock = FakeClock::new(1_767_225_600);
    let (d, a) = (desktop(), account());
    let oow = Ok(HttpResponse::json(
        401,
        r#"{"error":{"code":"timestamp_out_of_window","message":"x","details":{"server_time":1767225900}}}"#,
    ));
    let script = vec![oow, ok(&config_json(15)), ok(&rx_json(1500, 1))];
    let mut r = runner(script, &clock, vec![vec![5; 16]], &d, &a);
    r.step();
    let reqs = &r.api().transport().requests;
    assert_eq!(reqs[0].header("X-WYT-Timestamp"), Some("1767225600"));
    assert_eq!(reqs[1].header("X-WYT-Timestamp"), Some("1767225900"));
    // The later rx keeps the corrected time.
    assert_eq!(reqs[2].header("X-WYT-Timestamp"), Some("1767225900"));
}

fn first_notice(actions: &[(i64, Action)], origin: i64) -> Option<i64> {
    actions
        .iter()
        .find(|(_, a)| *a == Action::OfflineNotice)
        .map(|(t, _)| t - origin)
}

#[test]
fn standby_gap_is_not_offline_time_and_failures_after_resume_are_tolerated() {
    let clock = FakeClock::new(1_767_225_600);
    let (d, a) = (desktop(), account());
    // Config and one sample succeed; the network is down from then on (e.g. just after wake-up).
    let mut r = runner(
        vec![ok(&config_json(15)), ok(&rx_json(1500, 1))],
        &clock,
        vec![vec![5; 16]],
        &d,
        &a,
    );
    run_for(&mut r, &clock, 10);
    clock.advance(7_200); // two hours of standby
    let resumed_at = clock.now();
    let actions = run_for(&mut r, &clock, 120);
    // Without the resume handling the second failure (15 s later) would doom everything.
    // Now the grace period is measured from the wake-up: failures at +0, +15, +30, +45, +60
    // are tolerated, +75 is the first beyond 60 s.
    assert_eq!(first_notice(&actions, resumed_at), Some(75));
}

#[test]
fn a_single_failure_after_resume_followed_by_success_dooms_nothing() {
    let clock = FakeClock::new(1_767_225_600);
    let (d, a) = (desktop(), account());
    let script = vec![
        ok(&config_json(15)),
        ok(&rx_json(1500, 1)),
        Err(TransportError("network unreachable".into())), // first request after wake-up
        ok(&rx_json(1500, 1)),
    ];
    let mut r = runner(script, &clock, vec![vec![5; 16]], &d, &a);
    run_for(&mut r, &clock, 10);
    clock.advance(3_600);
    let actions = run_for(&mut r, &clock, 40);
    assert!(actions.is_empty(), "{actions:?}");
    let rx = r
        .api()
        .transport()
        .requests
        .iter()
        .filter(|q| q.path == "/v1/rx")
        .count();
    // t=0 ok; after wake-up: fail, ok, then a lone failure (script dry) - all tolerated.
    assert_eq!(rx, 4);
}

#[test]
fn power_resume_event_samples_immediately_and_restarts_the_offline_clock() {
    let clock = FakeClock::new(1_767_225_600);
    let (d, a) = (desktop(), account());
    let mut r = runner(
        vec![ok(&config_json(15)), ok(&rx_json(1500, 1))],
        &clock,
        vec![vec![5; 16]],
        &d,
        &a,
    );
    let flag = r.resume_flag();
    let origin = clock.now();
    run_for(&mut r, &clock, 20); // rx ok at 0, failures at 15
    flag.store(true, std::sync::atomic::Ordering::SeqCst);
    let actions = run_for(&mut r, &clock, 120); // flag seen at t=20: immediate sample, reset
    let rx_times = r.api().transport().requests.len();
    assert!(rx_times >= 4);
    // Offline time counts from the event at +20: failures +20, +35, +50, +65, +80 tolerated,
    // +95 is the first beyond 60 s.
    assert_eq!(first_notice(&actions, origin), Some(95));
}

#[test]
fn normal_iterations_do_not_look_like_a_resume() {
    let clock = FakeClock::new(1_767_225_600);
    let (d, a) = (desktop(), account());
    let mut r = runner(
        vec![ok(&config_json(15)), ok(&rx_json(1500, 1))],
        &clock,
        vec![vec![5; 16]],
        &d,
        &a,
    );
    let origin = clock.now();
    let actions = run_for(&mut r, &clock, 120);
    // Plain outage, no standby: the notice comes at +75 as in the offline test above.
    assert_eq!(first_notice(&actions, origin), Some(75));
}

fn config_with_access(access: &str, enforcement: &str) -> String {
    format!(
        r#"{{"server_time":1767225600,"account":{{"status":"mapped"}},
            "settings":{{"sample_interval_seconds":15,"grace_period_seconds":30,
              "kill_after_seconds":10,"offline_grace_period_seconds":60,"warn_seconds":300}},
            "ignore_processes":[],"watch_processes":[],
            "access":{access},"enforcement":{enforcement}}}"#
    )
}

#[test]
fn a_blocked_site_is_announced_and_closed_after_the_short_grace() {
    let clock = FakeClock::new(1_767_225_600);
    let (d, a) = (desktop(), account());
    let cfg = config_with_access(r#"{"block_sites":["youtube.com"]}"#, "{}");
    let mut script = vec![ok(&cfg)];
    script.extend((0..3).map(|_| ok(&rx_json(1500, 0))));
    let mut r = runner(script, &clock, vec![vec![5; 16]], &d, &a);
    let actions = run_for(&mut r, &clock, 20);
    assert!(
        actions.iter().any(|(t, a)| *t == 1_767_225_600
            && matches!(a, Action::Blocked(titles) if titles.len() == 1)),
        "{actions:?}"
    );
    let closed = actions
        .iter()
        .find(|(_, a)| matches!(a, Action::Close { id: 1, .. }))
        .map(|(t, _)| *t - 1_767_225_600);
    assert!(
        closed.is_some_and(|s| s <= 6),
        "closed after about 5 s: {closed:?}"
    );
}

#[test]
fn an_allowed_program_is_never_closed_for_a_time_limit() {
    let clock = FakeClock::new(1_767_225_600);
    let (d, a) = (desktop(), account());
    let cfg = config_with_access(r#"{"allow_apps":["firefox.exe"]}"#, "{}");
    let mut script = vec![ok(&cfg)];
    script.extend((0..3).map(|_| ok(&rx_json(0, 1))));
    let mut r = runner(script, &clock, vec![vec![5; 16]], &d, &a);
    let actions = run_for(&mut r, &clock, 60);
    assert!(
        !actions
            .iter()
            .any(|(_, a)| matches!(a, Action::AskClose(_) | Action::Close { .. })),
        "{actions:?}"
    );
}

#[test]
fn a_blocked_site_opened_between_two_reports_is_caught_without_waiting_for_the_next_one() {
    let clock = FakeClock::new(1_767_225_600);
    let origin = clock.now();
    let a = account();
    let d = FakeDesktop::new();
    d.add_process(10, "firefox.exe");
    let cfg = config_with_access(r#"{"block_sites":["youtube.com"]}"#, "{}");
    let mut script = vec![ok(&cfg)];
    script.extend((0..4).map(|_| ok(&rx_json(1500, 0))));
    let mut r = runner(script, &clock, vec![vec![5; 16]], &d, &a);

    // The first report (t+0) sees no window; the page opens at t+4, 11 s before the next report; the test stops at t+14.
    let mut actions = run_for(&mut r, &clock, 4);
    d.add_window(1, "YouTube - Mozilla Firefox", 10);
    actions.extend(run_for(&mut r, &clock, 10));

    let announced = actions
        .iter()
        .find(|(_, a)| matches!(a, Action::Blocked(_)))
        .map(|(t, _)| *t - origin);
    assert!(
        announced.is_some_and(|s| (4..=8).contains(&s)),
        "announced within a few seconds of opening, not at the next report at +15: {announced:?}"
    );
    let reports = r
        .api()
        .transport()
        .requests
        .iter()
        .filter(|q| q.path == "/v1/rx")
        .count();
    assert_eq!(reports, 1, "the quick checks send nothing to the server");
    let closed = actions
        .iter()
        .find(|(_, a)| matches!(a, Action::Close { id: 1, .. }))
        .map(|(t, _)| *t - origin);
    assert!(
        closed.is_some_and(|s| s <= 14),
        "closed before the next report: {closed:?}"
    );
}

#[derive(Default)]
struct Offers(std::cell::RefCell<Vec<String>>);

impl wyt_service::update::UpdateSink for Offers {
    fn offer(&self, offer: &wyt_core::protocol::ClientUpdate, _now: i64) {
        self.0.borrow_mut().push(offer.version.clone());
    }
}

#[test]
fn an_update_offer_of_the_server_reaches_the_updater() {
    let clock = FakeClock::new(1_767_225_600);
    let (d, a) = (desktop(), account());
    let offers = Offers::default();
    let with_offer = rx_json(1500, 1).replacen(
        '{',
        r#"{"update":{"version":"9.0.0","size":3,"sha256":"ab"},"#,
        1,
    );
    let script = vec![ok(&config_json(15)), ok(&rx_json(1500, 1)), ok(&with_offer)];
    let mut r = runner(script, &clock, vec![vec![5; 16]], &d, &a).with_updates(&offers);

    r.step();
    assert!(offers.0.borrow().is_empty(), "no offer, nothing to do");
    clock.advance(15);
    r.step();

    assert_eq!(*offers.0.borrow(), ["9.0.0"]);
}
