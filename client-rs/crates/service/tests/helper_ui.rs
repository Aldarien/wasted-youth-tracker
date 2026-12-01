//! The loop together with the helper hub and the in-memory pipe (P3-8.1, P3-8.3): the account
//! in `/v1/rx` comes from the OS identity of the pipe client, never from the helper's `Hello`,
//! and dialogs / close requests reach that helper.

use serde_json::Value;
use wyt_core::protocol::AccountRef;
use wyt_core::signing::NonceSource;
use wyt_core::signing::RequestSigner;
use wyt_core::{Clock as _, FakeClock};
use wyt_ipc::{AccountClaim, HelperMessage, ServiceMessage};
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
    d.add_window(1, "YouTube - Mozilla Firefox", 10);
    d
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
    let parent = pipe.connect(os_identity(2, PARENT, "parent"));
    parent.send(hello(2, PARENT, "parent"));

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

    let got = kid.received();
    assert_eq!(got[0], ServiceMessage::Ack);
    assert!(
        matches!(&got[1], ServiceMessage::ShowTimeUp { rows, .. } if rows[0].title.contains("YouTube"))
    );
    assert!(
        got.iter()
            .any(|m| matches!(m, ServiceMessage::CloseWindow { hwnd: 1, .. })),
        "{got:?}"
    );
    assert_eq!(
        parent.received(),
        vec![ServiceMessage::Ack],
        "other session untouched"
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
