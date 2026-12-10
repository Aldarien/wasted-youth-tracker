//! The loop together with the helper hub and the in-memory pipe (P3-8.1, P3-8.3): the account
//! in `/v1/rx` comes from the OS identity of the pipe client, never from the helper's `Hello`,
//! and dialogs / close requests reach that helper.

use serde_json::Value;
use wyt_core::protocol::AccountRef;
use wyt_core::signing::NonceSource;
use wyt_core::signing::RequestSigner;
use wyt_core::{Clock as _, FakeClock};
use wyt_ipc::{AccountClaim, HelperMessage, ServiceMessage, WindowInfo};
use wyt_platform::{FakeDesktop, NoAddressBar};
use wyt_service::api::ApiClient;
use wyt_service::hub::{FixedSession, HelperHub};
use wyt_service::pipe::{FakePipeHandle, FakePipeServer, PeerIdentity};
use wyt_service::runner::Runner;
use wyt_service::skew::SkewClock;
use wyt_service::transport::{HttpResponse, ScriptedTransport, TransportError};

const KID: &str = "S-1-5-21-1-2-3-1001";
const PARENT: &str = "S-1-5-21-1-2-3-1000";

struct Nonces(u8);

impl NonceSource for Nonces {
    fn next_nonce(&mut self) -> Vec<u8> {
        self.0 = self.0.wrapping_add(1);
        vec![self.0; 16]
    }
}

fn ok(body: &str) -> Result<HttpResponse, TransportError> {
    Ok(HttpResponse::json(200, body))
}

fn config_json() -> String {
    r#"{"server_time":1767225600,"account":{"status":"mapped"},
        "settings":{"sample_interval_seconds":15,"grace_period_seconds":30,
          "kill_after_seconds":10,"offline_grace_period_seconds":60,"warn_seconds":300},
        "ignore_processes":[],"watch_processes":[]}"#
        .to_owned()
}

fn rx_json(remaining: i64) -> String {
    format!(
        r#"{{"server_time":1767225600,"account":{{"status":"mapped"}},
            "limits":[{{"id":3,"name":"Games","locked":false,"remaining_seconds":{remaining},
              "total_seconds":3600,"current_slot":null,"next_slot":null}}],
            "windows":[{{"limit_ids":[3]}}]}}"#
    )
}

fn desktop() -> FakeDesktop {
    let d = FakeDesktop::new();
    d.add_process(10, "firefox.exe");
    d.add_window_in_session(1, "YouTube - Mozilla Firefox", 10, 1);
    d
}

/// What the child's helper sees in its session (the service cannot: it runs in session 0).
fn firefox() -> WindowInfo {
    WindowInfo {
        id: 1,
        title: "YouTube - Mozilla Firefox".into(),
        process: "firefox.exe".into(),
        url: Some("https://www.youtube.com/shorts/abc".into()),
        path: Some(r"C:\Program Files\Mozilla Firefox\firefox.exe".into()),
    }
}

fn os_identity(session: u32, sid: &str, name: &str) -> PeerIdentity {
    PeerIdentity {
        session,
        account: AccountRef {
            sid: sid.into(),
            name: name.into(),
        },
        pid: 99,
    }
}

fn hello(session: u32, sid: &str, name: &str) -> HelperMessage {
    HelperMessage::Hello {
        pid: 1,
        session,
        account: Some(AccountClaim {
            sid: sid.into(),
            name: name.into(),
        }),
    }
}

fn hub(active: Option<u32>) -> (HelperHub<FakePipeServer>, FakePipeHandle) {
    let (server, handle) = FakePipeServer::new();
    (
        HelperHub::new(server, Box::new(FixedSession(active))),
        handle,
    )
}

#[test]
fn rx_carries_the_os_verified_account_not_the_helpers_claim() {
    let clock = FakeClock::new(1_767_225_600);
    let (hub, pipe) = hub(Some(1));
    // The child's helper (kid, session 1) pretends to be the parent.
    let client = pipe.connect(os_identity(1, KID, "kid"));
    client.send(hello(1, PARENT, "parent"));
    client.auto_list_windows(vec![firefox()]);

    let d = desktop();
    let (skew_clock, handle) = SkewClock::new(clock.clone());
    let signer = RequestSigner::new(
        ed25519_dalek::SigningKey::from_bytes(&[7; 32]),
        skew_clock,
        Nonces(0),
    );
    let api = ApiClient::new(
        ScriptedTransport::new(vec![ok(&config_json()), ok(&rx_json(1500))]),
        signer,
        "",
        Some(7),
    )
    .with_skew(handle);
    let mut r = Runner::new(api, clock.clone(), &d, &NoAddressBar, &hub).with_ui(&hub);
    r.step();

    let reqs = &r.api().transport().requests;
    let rx = reqs.iter().find(|q| q.path == "/v1/rx").expect("an rx");
    let body: Value = serde_json::from_slice(&rx.body).unwrap();
    assert_eq!(body["account"]["sid"], KID);
    assert_eq!(body["account"]["name"], "kid");
    // The parent sees which program it was and which page.
    assert_eq!(
        body["windows"][0]["path"],
        r"C:\Program Files\Mozilla Firefox\firefox.exe"
    );
    assert_eq!(
        body["windows"][0]["url"],
        "https://www.youtube.com/shorts/abc"
    );
    let cfg = reqs
        .iter()
        .find(|q| q.path.starts_with("/v1/config"))
        .unwrap();
    assert!(cfg.path.contains(KID), "{}", cfg.path);
}

#[test]
fn nothing_is_sampled_while_no_helper_is_connected() {
    let clock = FakeClock::new(1_767_225_600);
    let (hub, _pipe) = hub(Some(1));
    let d = desktop();
    let (skew_clock, handle) = SkewClock::new(clock.clone());
    let signer = RequestSigner::new(
        ed25519_dalek::SigningKey::from_bytes(&[7; 32]),
        skew_clock,
        Nonces(0),
    );
    let api = ApiClient::new(ScriptedTransport::new(vec![]), signer, "", Some(7)).with_skew(handle);
    let mut r = Runner::new(api, clock, &d, &NoAddressBar, &hub).with_ui(&hub);
    r.step();
    assert!(r.api().transport().requests.is_empty());
}

#[test]
fn time_up_dialog_and_close_go_to_the_helper_of_the_account() {
    let clock = FakeClock::new(1_767_225_600);
    let (hub, pipe) = hub(Some(1));
    let kid = pipe.connect(os_identity(1, KID, "kid"));
    kid.send(hello(1, KID, "kid"));
    kid.auto_list_windows(vec![firefox()]);
    let d = desktop();
    let (skew_clock, handle) = SkewClock::new(clock.clone());
    let signer = RequestSigner::new(
        ed25519_dalek::SigningKey::from_bytes(&[7; 32]),
        skew_clock,
        Nonces(0),
    );
    let mut script = vec![ok(&config_json())];
    script.extend((0..3).map(|_| ok(&rx_json(0))));
    let api = ApiClient::new(ScriptedTransport::new(script), signer, "", Some(7)).with_skew(handle);
    let mut r = Runner::new(api, clock.clone(), &d, &NoAddressBar, &hub).with_ui(&hub);
    for _ in 0..35 {
        r.step();
        clock.advance(1);
    }

    // The loop also asked this helper for its windows every round; leave those requests out.
    let got: Vec<ServiceMessage> = kid
        .received()
        .into_iter()
        .filter(|m| !matches!(m, ServiceMessage::ListWindows { .. }))
        .collect();
    assert_eq!(got[0], ServiceMessage::Ack);
    assert!(
        matches!(&got[1], ServiceMessage::ShowTimeUp { rows, .. } if rows[0].title.contains("YouTube"))
    );
    assert!(
        got.iter()
            .any(|m| matches!(m, ServiceMessage::CloseWindow { hwnd: 1, .. })),
        "{got:?}"
    );
    // The helper closed it; the service did not post WM_CLOSE from session 0.
    assert!(d.closed().is_empty());
    let _ = clock.now();
}

#[test]
fn debug_mode_switches_error_windows_on_for_helpers_present_and_future() {
    // CB-014, CB-147
    use wyt_service::runner::HelperUi;
    let clock = FakeClock::new(1_767_225_600);
    let (hub, pipe) = hub(Some(1));
    let early = pipe.connect(os_identity(1, KID, "kid"));
    early.send(hello(1, KID, "kid"));
    hub.poll();
    assert_eq!(early.received(), vec![ServiceMessage::Ack]);

    let d = desktop();
    let (skew_clock, handle) = SkewClock::new(clock.clone());
    let signer = RequestSigner::new(
        ed25519_dalek::SigningKey::from_bytes(&[7; 32]),
        skew_clock,
        Nonces(0),
    );
    let api = ApiClient::new(ScriptedTransport::new(vec![]), signer, "", Some(7)).with_skew(handle);
    let _r = Runner::new(api, clock, &d, &NoAddressBar, &hub)
        .with_ui(&hub)
        .with_disable_enforcement(true);
    let on = ServiceMessage::ShowErrors { enabled: true };
    assert_eq!(early.received(), vec![ServiceMessage::Ack, on.clone()]);

    let late = pipe.connect(os_identity(2, PARENT, "parent"));
    late.send(hello(2, PARENT, "parent"));
    hub.poll();
    assert_eq!(late.received(), vec![ServiceMessage::Ack, on]);
}

fn runner_for<'a>(
    clock: &FakeClock,
    d: &'a FakeDesktop,
    hub: &'a HelperHub<FakePipeServer>,
    script: Vec<Result<HttpResponse, TransportError>>,
) -> Runner<'a, ScriptedTransport, FakeClock, Nonces> {
    let (skew_clock, handle) = SkewClock::new(clock.clone());
    let signer = RequestSigner::new(
        ed25519_dalek::SigningKey::from_bytes(&[7; 32]),
        skew_clock,
        Nonces(0),
    );
    let api = ApiClient::new(ScriptedTransport::new(script), signer, "", Some(7)).with_skew(handle);
    Runner::new(api, clock.clone(), d, &NoAddressBar, hub).with_ui(hub)
}

#[test]
fn the_reported_windows_are_the_helpers_not_the_services_own_view() {
    // HI-22: the service (session 0) would see this window on its own desktop; the helper in the
    // child's session sees another one. Only the helper's list is reported.
    let clock = FakeClock::new(1_767_225_600);
    let (hub, pipe) = hub(Some(1));
    let kid = pipe.connect(os_identity(1, KID, "kid"));
    kid.send(hello(1, KID, "kid"));
    kid.auto_list_windows(vec![WindowInfo {
        id: 77,
        title: "Minecraft".into(),
        process: "javaw.exe".into(),
        url: None,
        path: None,
    }]);
    let d = desktop();
    let mut r = runner_for(
        &clock,
        &d,
        &hub,
        vec![ok(&config_json()), ok(&rx_json(1500))],
    );
    r.step();
    let reqs = &r.api().transport().requests;
    let rx = reqs.iter().find(|q| q.path == "/v1/rx").expect("an rx");
    let body = String::from_utf8_lossy(&rx.body).into_owned();
    assert!(body.contains("Minecraft"), "{body}");
    assert!(!body.contains("YouTube"), "{body}");
}

#[test]
fn a_helper_that_dies_mid_request_means_nothing_to_enforce_this_round() {
    let clock = FakeClock::new(1_767_225_600);
    let (hub, pipe) = hub(Some(1));
    let kid = pipe.connect(os_identity(1, KID, "kid"));
    kid.send(hello(1, KID, "kid"));
    kid.die_when_asked_for_windows();
    let d = desktop();
    let mut r = runner_for(&clock, &d, &hub, vec![ok(&config_json())]);
    let actions = r.step();
    assert!(actions.is_empty());
    assert!(
        r.api()
            .transport()
            .requests
            .iter()
            .all(|q| q.path != "/v1/rx"),
        "samples were reported without a window list"
    );
    // The service did not fall back to enumerating (or closing) windows itself.
    assert!(d.closed().is_empty());
}

#[test]
fn text_being_typed_in_the_address_bar_is_not_sent() {
    let clock = FakeClock::new(1_767_225_600);
    let (hub, pipe) = hub(Some(1));
    let kid = pipe.connect(os_identity(1, KID, "kid"));
    kid.send(hello(1, KID, "kid"));
    let mut window = firefox();
    window.url = Some("something private".into());
    kid.auto_list_windows(vec![window]);
    let d = desktop();
    let mut r = runner_for(
        &clock,
        &d,
        &hub,
        vec![ok(&config_json()), ok(&rx_json(1500))],
    );
    r.step();
    let reqs = &r.api().transport().requests;
    let rx = reqs.iter().find(|q| q.path == "/v1/rx").expect("an rx");
    let body = String::from_utf8_lossy(&rx.body).into_owned();
    assert!(!body.contains("something private"), "{body}");
}

/// A path rule needs the address the helper read: only the `shorts` part of the site is blocked.
fn blocked_messages(url: &str, windows_in_answer: usize) -> Vec<ServiceMessage> {
    blocked_messages_on(url, windows_in_answer, desktop(), 8)
}

/// `d` is the service's own view of the desktop. In the real service it knows nothing of the
/// child's session (it runs in session 0): only the helper lists the windows.
fn blocked_messages_on(
    url: &str,
    windows_in_answer: usize,
    d: FakeDesktop,
    steps: u32,
) -> Vec<ServiceMessage> {
    let clock = FakeClock::new(1_767_225_600);
    let (hub, pipe) = hub(Some(1));
    let kid = pipe.connect(os_identity(1, KID, "kid"));
    kid.send(hello(1, KID, "kid"));
    let mut window = firefox();
    window.url = Some(url.into());
    kid.auto_list_windows(vec![window]);
    let (skew_clock, handle) = SkewClock::new(clock.clone());
    let signer = RequestSigner::new(
        ed25519_dalek::SigningKey::from_bytes(&[7; 32]),
        skew_clock,
        Nonces(0),
    );
    let config = config_json().replace(
        r#""watch_processes":[]"#,
        r#""watch_processes":[],"access":{"block_sites":["youtube.com/shorts"]}"#,
    );
    let rx = format!(
        r#"{{"server_time":1767225600,"account":{{"status":"mapped"}},"limits":[],
            "windows":[{}]}}"#,
        vec![r#"{"limit_ids":[]}"#; windows_in_answer].join(",")
    );
    let api = ApiClient::new(
        ScriptedTransport::new(vec![ok(&config), ok(&rx), ok(&rx)]),
        signer,
        "",
        Some(7),
    )
    .with_skew(handle);
    let mut r = Runner::new(api, clock.clone(), &d, &NoAddressBar, &hub).with_ui(&hub);
    for _ in 0..steps {
        r.step();
        clock.advance(1);
    }
    kid.received()
        .into_iter()
        .filter(|m| !matches!(m, ServiceMessage::ListWindows { .. }))
        .collect()
}

#[test]
fn a_path_rule_blocks_the_page_the_helper_read() {
    let got = blocked_messages("https://www.youtube.com/shorts/abc?feature=share", 0);
    assert!(
        got.iter()
            .any(|m| matches!(m, ServiceMessage::ShowBlocked { titles } if !titles.is_empty())),
        "{got:?}"
    );
    assert!(got
        .iter()
        .any(|m| matches!(m, ServiceMessage::CloseWindow { hwnd: 1, .. })));
}

#[test]
fn another_page_of_the_same_site_is_left_alone() {
    let got = blocked_messages("https://www.youtube.com/watch?v=1", 1);
    assert!(
        !got.iter().any(|m| matches!(
            m,
            ServiceMessage::CloseWindow { .. } | ServiceMessage::ShowTimeUp { .. }
        )),
        "{got:?}"
    );
}

#[test]
fn a_blocked_window_is_closed_and_then_ended_although_the_service_cannot_see_its_session() {
    // The helper lists the window; the service's own desktop is empty, as in session 0. The close
    // and the kill after it must still go to the helper.
    let got = blocked_messages_on(
        "https://www.youtube.com/shorts/abc",
        0,
        FakeDesktop::new(),
        30,
    );
    assert!(
        got.iter()
            .any(|m| matches!(m, ServiceMessage::CloseWindow { hwnd: 1, .. })),
        "the polite close: {got:?}"
    );
    assert!(
        got.iter()
            .any(|m| matches!(m, ServiceMessage::KillWindow { hwnd: 1, .. })),
        "the window survived, so its program is ended: {got:?}"
    );
}
