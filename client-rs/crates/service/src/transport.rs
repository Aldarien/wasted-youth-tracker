//! HTTP boundary. The service talks to the server only through [`Transport`], so the loop and
//! the enrollment are tested with [`ScriptedTransport`] and no network.

use std::collections::VecDeque;
use std::fmt;

/// One request. `path` is the absolute request target (prefix, `/v1/...` and query) exactly as
/// it was signed; the transport prepends the scheme and host.
#[derive(Clone, PartialEq, Eq)]
pub struct HttpRequest {
    pub method: &'static str,
    pub path: String,
    pub headers: Vec<(String, String)>,
    pub body: Vec<u8>,
}

// The body of an enrollment request contains the token: never print it.
impl fmt::Debug for HttpRequest {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("HttpRequest")
            .field("method", &self.method)
            .field("path", &self.path)
            .field("body_len", &self.body.len())
            .finish_non_exhaustive()
    }
}

impl HttpRequest {
    pub fn header(&self, name: &str) -> Option<&str> {
        self.headers
            .iter()
            .find(|(k, _)| k.eq_ignore_ascii_case(name))
            .map(|(_, v)| v.as_str())
    }
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct HttpResponse {
    pub status: u16,
    pub body: Vec<u8>,
    /// `Retry-After` in seconds, when present and numeric.
    pub retry_after_seconds: Option<u64>,
}

impl HttpResponse {
    pub fn json(status: u16, body: &str) -> Self {
        Self {
            status,
            body: body.as_bytes().to_vec(),
            retry_after_seconds: None,
        }
    }
}

/// No HTTP response at all: DNS, connect, TLS, timeout, reset.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct TransportError(pub String);

impl fmt::Display for TransportError {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str(&self.0)
    }
}

impl std::error::Error for TransportError {}

pub trait Transport {
    /// Send one request. Any HTTP status, including 4xx/5xx, is `Ok`.
    fn send(&mut self, req: &HttpRequest) -> Result<HttpResponse, TransportError>;
}

/// Test transport: returns scripted results in order and records every request. When the
/// script runs out it fails like an unreachable server.
#[derive(Debug, Default)]
pub struct ScriptedTransport {
    script: VecDeque<Result<HttpResponse, TransportError>>,
    pub requests: Vec<HttpRequest>,
}

impl ScriptedTransport {
    pub fn new(script: Vec<Result<HttpResponse, TransportError>>) -> Self {
        Self {
            script: script.into(),
            requests: Vec::new(),
        }
    }

    pub fn push(&mut self, r: Result<HttpResponse, TransportError>) {
        self.script.push_back(r);
    }
}

impl Transport for ScriptedTransport {
    fn send(&mut self, req: &HttpRequest) -> Result<HttpResponse, TransportError> {
        self.requests.push(req.clone());
        self.script.pop_front().unwrap_or_else(|| {
            Err(TransportError(
                "script exhausted: server unreachable".into(),
            ))
        })
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn scripted_transport_replays_in_order_then_fails() {
        let mut t = ScriptedTransport::new(vec![Ok(HttpResponse::json(200, "{}"))]);
        let req = HttpRequest {
            method: "GET",
            path: "/v1/config".into(),
            headers: vec![("X-A".into(), "1".into())],
            body: vec![],
        };
        assert_eq!(t.send(&req).unwrap().status, 200);
        assert!(t.send(&req).is_err());
        assert_eq!(t.requests.len(), 2);
        assert_eq!(req.header("x-a"), Some("1"));
    }

    #[test]
    fn debug_hides_the_body() {
        let req = HttpRequest {
            method: "POST",
            path: "/v1/enroll".into(),
            headers: vec![],
            body: b"super-secret-token".to_vec(),
        };
        assert!(!format!("{req:?}").contains("secret"));
    }
}
