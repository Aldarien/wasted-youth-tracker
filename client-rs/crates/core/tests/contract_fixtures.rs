//! Replays the shared v1 contract fixtures (`docs/api/fixtures/{enroll,config,rx}.json`, P3-3.4)
//! against the typed protocol and signing code. The PHP server replays the same files in
//! `ApiContractFixturesTest`, so both sides are checked against the same bytes.
//!
//! Per case: the signer must reproduce `X-WYT-Signature` byte for byte, a request built from the
//! typed structs must serialize to the fixture body, and the fixture response must parse into the
//! typed response (or error envelope) with the documented code.

use base64::engine::general_purpose::URL_SAFE_NO_PAD;
use base64::Engine;
use ed25519_dalek::SigningKey;
use serde_json::Value;
use wyt_core::protocol::{
    AccountRef, ConfigResponse, EnrollRequest, EnrollResponse, ErrorResponse, RxRequest,
    RxResponse, RxWindow,
};
use wyt_core::signing::{NonceSource, RequestSigner};
use wyt_core::FakeClock;

const ENROLL: &str = include_str!("../../../../docs/api/fixtures/enroll.json");
const CONFIG: &str = include_str!("../../../../docs/api/fixtures/config.json");
const RX: &str = include_str!("../../../../docs/api/fixtures/rx.json");

struct FixedNonce(Vec<u8>);

impl NonceSource for FixedNonce {
    fn next_nonce(&mut self) -> Vec<u8> {
        self.0.clone()
    }
}

fn str_of<'a>(v: &'a Value, key: &str) -> Option<&'a str> {
    v.get(key)?.as_str()
}

/// Build the typed enroll request from a fixture body; `None` when the body is deliberately
/// malformed (wrong types or missing required fields), which no typed client can produce.
fn typed_enroll(body: &Value) -> Option<EnrollRequest> {
    let opt = |k: &str| match body.get(k) {
        None => Some(None),
        Some(Value::String(s)) => Some(Some(s.clone())),
        Some(_) => None,
    };
    Some(EnrollRequest {
        token: str_of(body, "token")?.to_owned(),
        public_key: str_of(body, "public_key")?.to_owned(),
        device_name: opt("device_name")?,
        client_version: opt("client_version")?,
    })
}

fn typed_rx(body: &Value) -> Option<RxRequest> {
    let account = body.get("account")?;
    let windows = body
        .get("windows")?
        .as_array()?
        .iter()
        .map(|w| {
            Some(RxWindow {
                title: str_of(w, "title")?.to_owned(),
                hostname: match w.get("hostname")? {
                    Value::Null => None,
                    Value::String(s) => Some(s.clone()),
                    _ => return None,
                },
                process: str_of(w, "process")?.to_owned(),
                path: None,
                url: None,
            })
        })
        .collect::<Option<Vec<_>>>()?;
    Some(RxRequest {
        account: AccountRef {
            sid: str_of(account, "sid")?.to_owned(),
            name: str_of(account, "name")?.to_owned(),
        },
        last_error: str_of(body, "last_error")?.to_owned(),
        windows,
    })
}

#[derive(Default)]
struct Tally {
    cases: usize,
    signed: usize,
    typed_requests: usize,
    typed_responses: usize,
    errors: usize,
}

fn replay(name: &str, json: &str) -> Tally {
    let fx: Value = serde_json::from_str(json).unwrap();
    let seed = URL_SAFE_NO_PAD
        .decode(fx["client"]["seed"].as_str().unwrap())
        .unwrap();
    let key = SigningKey::from_bytes(&seed.try_into().unwrap());
    let mut tally = Tally::default();

    for case in fx["cases"].as_array().unwrap() {
        let case_name = case["name"].as_str().unwrap();
        let cname = format!("{name}/{case_name}");
        tally.cases += 1;
        let req = &case["request"];
        let headers = &req["headers"];
        let method = req["method"].as_str().unwrap();
        let target = req["target"].as_str().unwrap();
        let body = req["body"].as_str().unwrap();

        // 1. Signer: same key, clock, nonce and bytes must give the same signature. Cases whose
        // signature was made over different bytes on purpose (forged, tampered) are skipped, as
        // are malformed nonces which the signer can never produce.
        if let Some(sig) = str_of(headers, "X-WYT-Signature") {
            let ts: i64 = str_of(headers, "X-WYT-Timestamp").unwrap().parse().unwrap();
            let nonce_text = str_of(headers, "X-WYT-Nonce").unwrap();
            let honest = !["forged", "tamper", "bad_signature", "wrong", "possession"]
                .iter()
                .any(|w| case_name.contains(w));
            if let (Ok(nonce), true) = (URL_SAFE_NO_PAD.decode(nonce_text), honest) {
                let device = str_of(headers, "X-WYT-Device").and_then(|d| d.parse().ok());
                let mut signer =
                    RequestSigner::new(key.clone(), FakeClock::new(ts), FixedNonce(nonce));
                let h = signer.sign(device, method, target, body.as_bytes());
                assert_eq!(h.signature, sig, "{cname}: signature");
                assert_eq!(h.timestamp, ts.to_string(), "{cname}: timestamp");
                assert_eq!(h.nonce, nonce_text, "{cname}: nonce");
                tally.signed += 1;
            }
        }

        // 2. Request shape: typed structs serialize to the fixture body (semantic compare).
        let path = target.split('?').next().unwrap();
        if let Ok(parsed) = serde_json::from_str::<Value>(body) {
            let typed = match path {
                "/v1/enroll" => typed_enroll(&parsed).map(|r| serde_json::to_value(r).unwrap()),
                "/v1/rx" => typed_rx(&parsed).map(|r| serde_json::to_value(r).unwrap()),
                _ => None,
            };
            if let Some(v) = typed {
                assert_eq!(v, parsed, "{cname}: request body");
                tally.typed_requests += 1;
            }
        }

        // 3. Response: typed parse for 2xx, error envelope with the code otherwise.
        let status = case["response"]["status"].as_u64().unwrap();
        let rbody = case["response"]["body"].to_string();
        if status < 300 {
            match path {
                "/v1/enroll" => {
                    let r: EnrollResponse = serde_json::from_str(&rbody).unwrap();
                    assert_eq!(
                        r.device_id,
                        case["response"]["body"]["device_id"].as_u64().unwrap(),
                        "{cname}"
                    );
                }
                "/v1/config" => {
                    let r: ConfigResponse = serde_json::from_str(&rbody).unwrap();
                    assert_eq!(r.server_time, fx["now"].as_i64().unwrap(), "{cname}");
                }
                "/v1/rx" => {
                    let r: RxResponse = serde_json::from_str(&rbody).unwrap();
                    let sent = serde_json::from_str::<Value>(body)
                        .ok()
                        .and_then(|b| b["windows"].as_array().map(Vec::len));
                    if let Some(n) = sent {
                        assert_eq!(r.windows.len(), n, "{cname}: windows by index");
                    }
                }
                other => panic!("{cname}: unexpected path {other}"),
            }
            tally.typed_responses += 1;
        } else {
            let e: ErrorResponse = serde_json::from_str(&rbody).unwrap();
            let want = &case["response"]["body"]["error"];
            assert_eq!(
                e.error.code,
                want["code"].as_str().unwrap(),
                "{cname}: code"
            );
            if e.error.code == "timestamp_out_of_window" {
                assert!(e.error.server_time().is_some(), "{cname}: server_time");
                assert_eq!(
                    e.error.server_time(),
                    want["details"]["server_time"].as_i64(),
                    "{cname}"
                );
            }
            tally.errors += 1;
        }
    }
    tally
}

#[test]
fn enroll_fixtures() {
    let t = replay("enroll", ENROLL);
    assert!(t.cases >= 8 && t.signed >= 4 && t.typed_requests >= 2 && t.errors >= 5);
    assert!(t.typed_responses >= 2);
}

#[test]
fn config_fixtures() {
    let t = replay("config", CONFIG);
    assert!(t.cases >= 8 && t.signed >= 6 && t.typed_responses >= 2 && t.errors >= 5);
}

#[test]
fn rx_fixtures() {
    let t = replay("rx", RX);
    assert!(t.cases >= 6 && t.signed >= 4 && t.typed_requests >= 3 && t.errors >= 3);
    assert!(t.typed_responses >= 2);
}
