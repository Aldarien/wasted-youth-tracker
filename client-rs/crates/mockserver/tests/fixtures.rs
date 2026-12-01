//! Replays the shared contract fixtures (`docs/api/fixtures`, the same bytes the PHP server and
//! the Rust client are tested with) against the mock, with a fresh state per case, and signs
//! live requests with the real `wyt-core` signer.

use serde_json::Value;
use wyt_core::clock::FakeClock;
use wyt_core::signing::{NonceSource, RequestSigner};
use wyt_mockserver::{Mock, Request};

const ENROLL: &str = include_str!("../../../../docs/api/fixtures/enroll.json");
const CONFIG: &str = include_str!("../../../../docs/api/fixtures/config.json");
const RX: &str = include_str!("../../../../docs/api/fixtures/rx.json");
const RX_BATCH: &str = include_str!("../../../../docs/api/fixtures/rx-batch.json");
const UNINSTALL: &str = include_str!("../../../../docs/api/fixtures/uninstall.json");

/// `"*"` in the expected body matches any string; everything else must be equal.
fn matches(expected: &Value, got: &Value) -> bool {
    match (expected, got) {
        (Value::String(e), Value::String(_)) if e == "*" => true,
        (Value::Object(e), Value::Object(g)) => {
            e.len() == g.len()
                && e.iter()
                    .all(|(k, v)| g.get(k).is_some_and(|x| matches(v, x)))
        }
        (Value::Array(e), Value::Array(g)) => {
            e.len() == g.len() && e.iter().zip(g).all(|(a, b)| matches(a, b))
        }
        _ => expected == got,
    }
}

fn request(case: &Value) -> Request {
    let r = &case["request"];
    Request {
        method: r["method"].as_str().unwrap().into(),
        target: r["target"].as_str().unwrap().into(),
        headers: r["headers"]
            .as_object()
            .into_iter()
            .flatten()
            .map(|(k, v)| (k.clone(), v.as_str().unwrap().into()))
            .collect(),
        body: r["body"].as_str().unwrap().as_bytes().to_vec(),
    }
}

/// Replay every case; returns how many were run. `skip` names cases the mock does not model.
fn replay(file: &str, skip: &[&str]) -> usize {
    let fx: Value = serde_json::from_str(file).unwrap();
    let now = fx["now"].as_i64().unwrap();
    let mut run = 0;
    for case in fx["cases"].as_array().unwrap() {
        let name = case["name"].as_str().unwrap();
        if skip.contains(&name) {
            continue;
        }
        let mut mock = Mock::from_fixture_state(&fx["state"], case.get("state"));
        let res = mock.handle(now, &request(case));
        let expected = &case["response"];
        assert_eq!(
            u64::from(res.status),
            expected["status"].as_u64().unwrap(),
            "{name}: status, body {}",
            res.body
        );
        assert!(
            matches(&expected["body"], &res.body),
            "{name}:\n expected {}\n got      {}",
            expected["body"],
            res.body
        );
        run += 1;
    }
    run
}

#[test]
fn replays_enroll_fixtures() {
    assert!(replay(ENROLL, &[]) >= 8);
}

#[test]
fn replays_config_fixtures() {
    assert!(replay(CONFIG, &[]) >= 12);
}

#[test]
fn replays_rx_fixtures() {
    assert!(replay(RX, &[]) >= 10);
}

#[test]
fn replays_uninstall_fixtures() {
    assert!(replay(UNINSTALL, &[]) >= 8);
}

#[test]
fn replays_rx_batch_fixtures_that_the_mock_models() {
    // The mock checks the shape and idempotency of a batch, not the clock-skew and age rules
    // (`clock_skew`, `sample_too_old`), nor does it skip samples older than recorded activity.
    let n = replay(
        RX_BATCH,
        &["rx_batch_clock_skew", "rx_batch_sample_too_old"],
    );
    assert!(n >= 1);
}

struct Fixed(u8);

impl NonceSource for Fixed {
    fn next_nonce(&mut self) -> Vec<u8> {
        self.0 = self.0.wrapping_add(1);
        vec![self.0; 16]
    }
}

fn signed(
    signer: &mut RequestSigner<FakeClock, Fixed>,
    device: Option<u64>,
    method: &str,
    target: &str,
    body: &str,
) -> Request {
    let h = signer.sign(device, method, target, body.as_bytes());
    Request {
        method: method.into(),
        target: target.into(),
        headers: h
            .pairs()
            .into_iter()
            .map(|(k, v)| (k.to_owned(), v))
            .collect(),
        body: body.as_bytes().to_vec(),
    }
}

#[test]
fn a_real_signer_enrolls_syncs_and_uninstalls_end_to_end() {
    use base64::engine::general_purpose::URL_SAFE_NO_PAD;
    use base64::Engine;
    let fx: Value = serde_json::from_str(include_str!(
        "../../../../docs/api/fixtures/signature-vectors.json"
    ))
    .unwrap();
    let seed = URL_SAFE_NO_PAD
        .decode(fx["keypair"]["seed"].as_str().unwrap())
        .unwrap();
    let key = ed25519_dalek::SigningKey::from_bytes(&seed.try_into().unwrap());
    let now = 1_800_000_000;
    let mut signer = RequestSigner::new(key, FakeClock::new(now), Fixed(0));
    let mut mock = Mock::new();
    let control = |m: &mut Mock, p: &str, b: Value| m.control(now, "POST", p, &b);

    control(
        &mut mock,
        "/_mock/token",
        serde_json::json!({"token": "tok-A", "expires_in": 3600}),
    );
    let enroll_body = format!(
        r#"{{"token":"tok-A","public_key":"{}","device_name":"CI-PC"}}"#,
        signer.public_key()
    );
    let r = mock.handle(
        now,
        &signed(&mut signer, None, "POST", "/v1/enroll", &enroll_body),
    );
    assert_eq!((r.status, r.body["device_id"].as_u64()), (201, Some(1)));
    // The token is single use.
    let again = mock.handle(
        now,
        &signed(&mut signer, None, "POST", "/v1/enroll", &enroll_body),
    );
    assert_eq!(again.body["error"]["code"], "token_invalid");

    let cfg = mock.handle(
        now,
        &signed(&mut signer, Some(1), "GET", "/v1/config?sid=S-1-5-18", ""),
    );
    assert_eq!(cfg.status, 200, "{}", cfg.body);
    assert_eq!(cfg.body["account"]["status"], "mapped");

    // A tampered body is a bad signature, a skewed server clock is reported with server_time.
    let mut bad = signed(&mut signer, Some(1), "POST", "/v1/rx", "{}");
    bad.body = b"{ }".to_vec();
    assert_eq!(
        mock.handle(now, &bad).body["error"]["code"],
        "bad_signature"
    );
    let skewed = mock.handle(
        now + 600,
        &signed(&mut signer, Some(1), "GET", "/v1/config?sid=S-1-5-18", ""),
    );
    assert_eq!(skewed.body["error"]["code"], "timestamp_out_of_window");
    assert_eq!(skewed.body["error"]["details"]["server_time"], now + 600);

    // Uninstall: wrong code, then the right one; the device is revoked afterwards.
    control(
        &mut mock,
        "/_mock/uninstall-code",
        serde_json::json!({"device_id": 1, "code": "K7QM2-9XWPD"}),
    );
    let wrong = mock.handle(
        now,
        &signed(
            &mut signer,
            Some(1),
            "POST",
            "/v1/uninstall",
            r#"{"code":"NOPE"}"#,
        ),
    );
    assert_eq!(wrong.body["error"]["code"], "uninstall_code_invalid");
    let right = mock.handle(
        now,
        &signed(
            &mut signer,
            Some(1),
            "POST",
            "/v1/uninstall",
            r#"{"code":"k7qm2 9xwpd"}"#,
        ),
    );
    assert_eq!(right.status, 200);
    let after = mock.handle(
        now,
        &signed(&mut signer, Some(1), "GET", "/v1/config?sid=S-1-5-18", ""),
    );
    assert_eq!(after.body["error"]["code"], "device_revoked");

    // The request log has no bodies and no queries.
    let state = mock.control(now, "GET", "/_mock/state", &Value::Null);
    let text = state.body.to_string();
    assert!(!text.contains("tok-A") && !text.contains("sid="), "{text}");
}
