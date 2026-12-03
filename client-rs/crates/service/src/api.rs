//! Signed v1 API client (`docs/api/v1.md`): builds the signed request, calls the [`Transport`]
//! and turns the answer into typed results or an [`ApiError`].

use std::fmt;

use serde::de::DeserializeOwned;
use wyt_core::protocol::{
    AccountRef, ConfigResponse, EnrollRequest, EnrollResponse, ErrorResponse, RxBatchRequest,
    RxRequest, RxResponse,
};
use wyt_core::signing::{NonceSource, RequestSigner};
use wyt_core::Clock;

use crate::enroll::EnrollToken;
use crate::skew::SkewHandle;
use crate::transport::{HttpRequest, HttpResponse, Transport, TransportError};

/// 16 random bytes per request from the OS RNG (spec: 16 to 64 bytes).
#[derive(Debug, Clone, Copy, Default)]
pub struct OsNonce;

impl NonceSource for OsNonce {
    fn next_nonce(&mut self) -> Vec<u8> {
        let mut n = vec![0u8; 16];
        // A failing OS RNG means the machine is broken; a constant nonce would only be rejected
        // as a replay, so fail loudly instead.
        getrandom::getrandom(&mut n).expect("OS random number generator unavailable");
        n
    }
}

/// Why a call did not produce a usable 2xx answer.
#[derive(Debug, Clone, PartialEq, Eq)]
pub enum ApiError {
    /// No HTTP answer (connect, TLS, timeout...). The server counts as unreachable.
    Network(TransportError),
    /// The server answered with a non-2xx status.
    Rejected {
        status: u16,
        code: String,
        message: String,
        /// `error.details.server_time` of `timestamp_out_of_window`.
        server_time: Option<i64>,
        retry_after_seconds: Option<u64>,
    },
    /// 2xx but the body is not what the spec says.
    Malformed(String),
}

impl ApiError {
    /// Stable error code of a rejection (`bad_signature`, `token_invalid`, ...).
    pub fn code(&self) -> Option<&str> {
        match self {
            ApiError::Rejected { code, .. } => Some(code),
            _ => None,
        }
    }
}

impl fmt::Display for ApiError {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            ApiError::Network(e) => write!(f, "server unreachable: {e}"),
            ApiError::Rejected {
                status,
                code,
                message,
                ..
            } => write!(f, "server answered {status} {code}: {message}"),
            ApiError::Malformed(m) => write!(f, "unexpected server answer: {m}"),
        }
    }
}

impl std::error::Error for ApiError {}

fn rejected(resp: &HttpResponse) -> ApiError {
    match serde_json::from_slice::<ErrorResponse>(&resp.body) {
        Ok(e) => ApiError::Rejected {
            status: resp.status,
            server_time: e.error.server_time(),
            code: e.error.code,
            message: e.error.message,
            retry_after_seconds: resp.retry_after_seconds,
        },
        Err(_) => ApiError::Rejected {
            status: resp.status,
            code: format!("http_{}", resp.status),
            message: "non-JSON error body".into(),
            server_time: None,
            retry_after_seconds: resp.retry_after_seconds,
        },
    }
}

pub struct ApiClient<T: Transport, C: Clock, N: NonceSource> {
    transport: T,
    signer: RequestSigner<C, N>,
    /// Path prefix of the server URL (may be empty); part of every signed path.
    prefix: String,
    device: Option<u64>,
    skew: Option<SkewHandle>,
    /// Timestamp of the most recent signature, to compute the skew correction.
    last_timestamp: i64,
}

impl<T: Transport, C: Clock, N: NonceSource> fmt::Debug for ApiClient<T, C, N> {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("ApiClient")
            .field("prefix", &self.prefix)
            .field("device", &self.device)
            .finish_non_exhaustive()
    }
}

impl<T: Transport, C: Clock, N: NonceSource> ApiClient<T, C, N> {
    pub fn new(
        transport: T,
        signer: RequestSigner<C, N>,
        prefix: &str,
        device: Option<u64>,
    ) -> Self {
        Self {
            transport,
            signer,
            prefix: prefix.trim_end_matches('/').to_owned(),
            device,
            skew: None,
            last_timestamp: 0,
        }
    }

    /// Correct the signing clock when the server reports `timestamp_out_of_window`.
    #[must_use]
    pub fn with_skew(mut self, handle: SkewHandle) -> Self {
        self.skew = Some(handle);
        self
    }

    pub fn transport(&self) -> &T {
        &self.transport
    }

    pub fn transport_mut(&mut self) -> &mut T {
        &mut self.transport
    }

    /// Sign and send one request; `route` is `/v1/...` plus optional query. A
    /// `timestamp_out_of_window` answer that carries `server_time` corrects the clock and the
    /// request is repeated once with a fresh nonce and signature (it was never accepted, so the
    /// repeat is not a replay and does not count as a failure).
    fn call(
        &mut self,
        method: &'static str,
        route: &str,
        device: Option<u64>,
        body: Vec<u8>,
    ) -> Result<HttpResponse, ApiError> {
        match self.call_once(method, route, device, &body) {
            Err(ApiError::Rejected {
                code,
                server_time: Some(server_time),
                ..
            }) if code == "timestamp_out_of_window" && self.skew.is_some() => {
                // Only reachable with a handle; the first attempt's timestamp is in `last_ts`.
                if let Some(h) = &self.skew {
                    h.correct(self.last_timestamp, server_time);
                }
                self.call_once(method, route, device, &body)
            }
            other => other,
        }
    }

    fn call_once(
        &mut self,
        method: &'static str,
        route: &str,
        device: Option<u64>,
        body: &[u8],
    ) -> Result<HttpResponse, ApiError> {
        let body = body.to_vec();
        let path = format!("{}{route}", self.prefix);
        let signed = self.signer.sign(device, method, &path, &body);
        self.last_timestamp = signed.timestamp.parse().unwrap_or_default();
        let mut headers: Vec<(String, String)> = signed
            .pairs()
            .into_iter()
            .map(|(k, v)| (k.to_owned(), v))
            .collect();
        headers.push(("Accept".into(), "application/json".into()));
        // The server lists it per device and flags old clients; it is not part of the signature.
        headers.push(("X-WYT-Client-Version".into(), CLIENT_VERSION.into()));
        if method == "POST" {
            headers.push(("Content-Type".into(), "application/json".into()));
        }
        let req = HttpRequest {
            method,
            path,
            headers,
            body,
        };
        let resp = self.transport.send(&req).map_err(ApiError::Network)?;
        if (200..300).contains(&resp.status) {
            Ok(resp)
        } else {
            Err(rejected(&resp))
        }
    }

    fn parse<R: DeserializeOwned>(resp: &HttpResponse) -> Result<R, ApiError> {
        serde_json::from_slice(&resp.body).map_err(|e| ApiError::Malformed(e.to_string()))
    }

    /// `POST /v1/enroll`, signed with the new key and without a device header.
    pub fn enroll(
        &mut self,
        token: &EnrollToken,
        device_name: Option<String>,
        client_version: Option<String>,
    ) -> Result<EnrollResponse, ApiError> {
        let req = EnrollRequest {
            token: token.expose().to_owned(),
            public_key: self.signer.public_key(),
            device_name,
            client_version,
        };
        let body = serde_json::to_vec(&req).map_err(|e| ApiError::Malformed(e.to_string()))?;
        drop(req);
        let resp = self.call("POST", "/v1/enroll", None, body)?;
        Self::parse(&resp)
    }

    /// `POST /v1/uninstall` (signed, device header): asks the server to accept a parent's
    /// uninstall code. The endpoint is specified in `docs/client-installer.md` and is a server
    /// follow-up (P3-12.6); the code is never logged or stored.
    pub fn uninstall(&mut self, code: &str) -> Result<(), ApiError> {
        let body = serde_json::to_vec(&serde_json::json!({ "code": code }))
            .map_err(|e| ApiError::Malformed(e.to_string()))?;
        self.call("POST", "/v1/uninstall", self.device, body)?;
        Ok(())
    }

    /// `POST /v1/time-request` (signed): the child of `account` asks for more time. Returns the
    /// server's `status` (`sent`, `already_sent`, `not_tracked`).
    pub fn time_request(&mut self, account: &AccountRef) -> Result<String, ApiError> {
        let body = serde_json::to_vec(&serde_json::json!({
            "account": { "sid": account.sid, "name": account.name }
        }))
        .map_err(|e| ApiError::Malformed(e.to_string()))?;
        let resp = self.call("POST", "/v1/time-request", self.device, body)?;
        let value: serde_json::Value = Self::parse(&resp)?;
        Ok(value["status"].as_str().unwrap_or("").to_owned())
    }

    /// `GET /v1/config?sid=...` (signed, empty body).
    pub fn config(&mut self, sid: &str) -> Result<ConfigResponse, ApiError> {
        let route = format!("/v1/config?sid={}", percent_encode(sid));
        let resp = self.call("GET", &route, self.device, Vec::new())?;
        Self::parse(&resp)
    }

    /// `POST /v1/rx`.
    pub fn rx(&mut self, req: &RxRequest) -> Result<RxResponse, ApiError> {
        let body = serde_json::to_vec(req).map_err(|e| ApiError::Malformed(e.to_string()))?;
        let resp = self.call("POST", "/v1/rx", self.device, body)?;
        Self::parse(&resp)
    }

    /// `GET /v1/client-package` (signed, empty body): the installer approved for this device.
    pub fn client_package(&mut self) -> Result<Vec<u8>, ApiError> {
        let resp = self.call("GET", "/v1/client-package", self.device, Vec::new())?;
        Ok(resp.body)
    }

    /// `POST /v1/rx` with an offline batch (`samples` + `idempotency_key`). A 200 means the
    /// server has the batch (recorded now, or earlier when `batch.duplicate`); the answer's
    /// `windows` is empty.
    pub fn rx_batch(&mut self, req: &RxBatchRequest) -> Result<RxResponse, ApiError> {
        let body = serde_json::to_vec(req).map_err(|e| ApiError::Malformed(e.to_string()))?;
        let resp = self.call("POST", "/v1/rx", self.device, body)?;
        Self::parse(&resp)
    }
}

/// Percent-encode everything but RFC 3986 unreserved characters. The result is what is both
/// sent and signed, so it must be deterministic.
fn percent_encode(s: &str) -> String {
    use std::fmt::Write as _;
    let mut out = String::with_capacity(s.len());
    for b in s.bytes() {
        if b.is_ascii_alphanumeric() || matches!(b, b'-' | b'.' | b'_' | b'~') {
            out.push(char::from(b));
        } else {
            let _ = write!(out, "%{b:02X}");
        }
    }
    out
}

/// What this build reports to the server with every request.
pub const CLIENT_VERSION: &str = env!("CARGO_PKG_VERSION");

#[cfg(test)]
mod tests {
    use super::*;
    use crate::skew::SkewClock;
    use crate::transport::ScriptedTransport;
    use ed25519_dalek::SigningKey;
    use wyt_core::FakeClock;

    struct Nonce(u8);
    impl NonceSource for Nonce {
        fn next_nonce(&mut self) -> Vec<u8> {
            self.0 += 1;
            vec![self.0; 16]
        }
    }

    const CONFIG: &str = r#"{"server_time":1,"account":{"status":"mapped"}}"#;
    const OOW: &str = r#"{"error":{"code":"timestamp_out_of_window","message":"x","details":{"server_time":5000}}}"#;

    fn client(
        script: Vec<Result<HttpResponse, TransportError>>,
    ) -> (
        ApiClient<ScriptedTransport, SkewClock<FakeClock>, Nonce>,
        FakeClock,
    ) {
        let raw = FakeClock::new(1_000);
        let (clock, handle) = SkewClock::new(raw.clone());
        let signer = RequestSigner::new(SigningKey::from_bytes(&[1; 32]), clock, Nonce(0));
        let c = ApiClient::new(ScriptedTransport::new(script), signer, "/wyt", Some(7))
            .with_skew(handle);
        (c, raw)
    }

    #[test]
    fn config_signs_the_exact_target_including_prefix_and_query() {
        let (mut c, _) = client(vec![Ok(HttpResponse::json(200, CONFIG))]);
        c.config("S-1-5-21-1-2-3-1001").unwrap();
        let r = &c.transport().requests[0];
        assert_eq!(r.method, "GET");
        assert_eq!(r.path, "/wyt/v1/config?sid=S-1-5-21-1-2-3-1001");
        assert_eq!(r.header("X-WYT-Device"), Some("7"));
        assert!(r.body.is_empty());
    }

    #[test]
    fn every_request_reports_the_client_version() {
        let (mut c, _) = client(vec![
            Ok(HttpResponse::json(200, CONFIG)),
            Ok(HttpResponse::json(200, CONFIG)),
        ]);
        c.config("S").unwrap();
        c.config("S").unwrap();
        for r in &c.transport().requests {
            assert_eq!(r.header("X-WYT-Client-Version"), Some(CLIENT_VERSION));
        }
        assert!(
            CLIENT_VERSION.split('.').count() >= 2,
            "a dotted number, which is what the server accepts"
        );
    }

    #[test]
    fn query_values_are_percent_encoded() {
        assert_eq!(percent_encode("a b&c/é"), "a%20b%26c%2F%C3%A9");
    }

    #[test]
    fn timestamp_out_of_window_corrects_the_clock_and_retries_once() {
        let (mut c, _) = client(vec![
            Ok(HttpResponse::json(401, OOW)),
            Ok(HttpResponse::json(200, CONFIG)),
        ]);
        c.config("S").unwrap();
        let reqs = &c.transport().requests;
        assert_eq!(reqs.len(), 2);
        assert_eq!(reqs[0].header("X-WYT-Timestamp"), Some("1000"));
        assert_eq!(reqs[1].header("X-WYT-Timestamp"), Some("5000"));
        assert_ne!(reqs[0].header("X-WYT-Nonce"), reqs[1].header("X-WYT-Nonce"));
    }

    #[test]
    fn a_second_out_of_window_answer_is_returned_not_looped() {
        let (mut c, _) = client(vec![
            Ok(HttpResponse::json(401, OOW)),
            Ok(HttpResponse::json(401, OOW)),
            Ok(HttpResponse::json(200, CONFIG)),
        ]);
        let e = c.config("S").unwrap_err();
        assert_eq!(e.code(), Some("timestamp_out_of_window"));
        assert_eq!(c.transport().requests.len(), 2);
    }

    #[test]
    fn error_bodies_and_retry_after_are_parsed() {
        let mut limited = HttpResponse::json(
            429,
            r#"{"error":{"code":"rate_limited","message":"slow down"}}"#,
        );
        limited.retry_after_seconds = Some(30);
        let (mut c, _) = client(vec![Ok(limited), Ok(HttpResponse::json(502, "<html>"))]);
        match c.config("S").unwrap_err() {
            ApiError::Rejected {
                status,
                code,
                retry_after_seconds,
                ..
            } => assert_eq!(
                (status, code.as_str(), retry_after_seconds),
                (429, "rate_limited", Some(30))
            ),
            other => panic!("{other:?}"),
        }
        assert_eq!(c.config("S").unwrap_err().code(), Some("http_502"));
    }

    #[test]
    fn garbage_2xx_body_is_malformed() {
        let (mut c, _) = client(vec![Ok(HttpResponse::json(200, "nope"))]);
        assert!(matches!(c.config("S"), Err(ApiError::Malformed(_))));
    }

    #[test]
    fn transport_failure_is_network_error() {
        let (mut c, _) = client(vec![]);
        assert!(matches!(c.config("S"), Err(ApiError::Network(_))));
    }
}
