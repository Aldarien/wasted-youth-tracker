//! The client half of the shared `docs/api/fixtures/uninstall.json` (the server replays the same
//! file in `ApiContractFixturesTest`). For every case that carries a code and a signature the
//! client must produce the fixture's request byte for byte (same body, same signature) and map
//! the fixture's answer to the typed result.

use base64::engine::general_purpose::URL_SAFE_NO_PAD;
use base64::Engine;
use ed25519_dalek::SigningKey;
use serde_json::Value;
use wyt_core::signing::{NonceSource, RequestSigner};
use wyt_core::FakeClock;
use wyt_service::api::{ApiClient, ApiError};
use wyt_service::transport::{HttpResponse, ScriptedTransport};

const FIXTURE: &str = include_str!("../../../../docs/api/fixtures/uninstall.json");

struct FixedNonce(Vec<u8>);

impl NonceSource for FixedNonce {
    fn next_nonce(&mut self) -> Vec<u8> {
        self.0.clone()
    }
}

fn decode(s: &str) -> Vec<u8> {
    URL_SAFE_NO_PAD.decode(s).unwrap()
}

#[test]
fn client_requests_and_answers_match_the_shared_fixture() {
    let doc: Value = serde_json::from_str(FIXTURE).unwrap();
    let seed: [u8; 32] = decode(doc["client"]["seed"].as_str().unwrap())
        .try_into()
        .unwrap();
    let cases = doc["cases"].as_array().unwrap();
    let mut replayed = 0;

    for case in cases {
        let name = case["name"].as_str().unwrap();
        let req = &case["request"];
        let headers = req["headers"].as_object().unwrap();
        let body = req["body"].as_str().unwrap();
        let code = serde_json::from_str::<Value>(body)
            .ok()
            .and_then(|b| b["code"].as_str().map(str::to_owned));
        // Deliberately unsigned, or a body the client would never build (no code).
        let (Some(code), Some(nonce), Some(timestamp)) = (
            code,
            headers.get("X-WYT-Nonce").and_then(Value::as_str),
            headers.get("X-WYT-Timestamp").and_then(Value::as_str),
        ) else {
            continue;
        };

        let response = &case["response"];
        let status = response["status"].as_u64().unwrap() as u16;
        let transport = ScriptedTransport::new(vec![Ok(HttpResponse::json(
            status,
            &response["body"].to_string(),
        ))]);
        let signer = RequestSigner::new(
            SigningKey::from_bytes(&seed),
            FakeClock::new(timestamp.parse().unwrap()),
            FixedNonce(decode(nonce)),
        );
        let device = headers["X-WYT-Device"].as_str().unwrap().parse().unwrap();
        let mut client = ApiClient::new(transport, signer, "", Some(device));

        let result = client.uninstall(&code);

        let sent = &client.transport().requests[0];
        assert_eq!(sent.method, req["method"].as_str().unwrap(), "{name}");
        assert_eq!(sent.path, req["target"].as_str().unwrap(), "{name}");
        assert_eq!(String::from_utf8_lossy(&sent.body), body, "{name}: body");
        for (header, value) in headers {
            assert_eq!(sent.header(header), value.as_str(), "{name}: {header}");
        }

        if status == 200 {
            assert!(result.is_ok(), "{name}: {result:?}");
        } else {
            let expected = response["body"]["error"]["code"].as_str().unwrap();
            match result {
                Err(e @ ApiError::Rejected { .. }) => {
                    assert_eq!(e.code(), Some(expected), "{name}")
                }
                other => panic!("{name}: expected rejection {expected}, got {other:?}"),
            }
        }
        replayed += 1;
    }
    assert!(replayed >= 8, "only {replayed} cases replayed");
}
