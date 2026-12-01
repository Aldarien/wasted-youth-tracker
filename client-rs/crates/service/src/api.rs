//! Signed v1 API client (`docs/api/v1.md`): builds the signed request, calls the [`Transport`]
//! and turns the answer into typed results or an [`ApiError`].

use std::fmt;

use serde::de::DeserializeOwned;
use wyt_core::protocol::{EnrollRequest, EnrollResponse, ErrorResponse};
use wyt_core::signing::{NonceSource, RequestSigner};
use wyt_core::Clock;

use crate::enroll::EnrollToken;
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
        }
    }

    pub fn transport(&self) -> &T {
        &self.transport
    }

    pub fn transport_mut(&mut self) -> &mut T {
        &mut self.transport
    }

    /// Sign and send one request; `route` is `/v1/...` plus optional query.
    fn call(
        &mut self,
        method: &'static str,
        route: &str,
        device: Option<u64>,
        body: Vec<u8>,
    ) -> Result<HttpResponse, ApiError> {
        let path = format!("{}{route}", self.prefix);
        let signed = self.signer.sign(device, method, &path, &body);
        let mut headers: Vec<(String, String)> = signed
            .pairs()
            .into_iter()
            .map(|(k, v)| (k.to_owned(), v))
            .collect();
        headers.push(("Accept".into(), "application/json".into()));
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
}
