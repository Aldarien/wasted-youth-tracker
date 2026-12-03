//! The real [`Transport`]: `ureq` with rustls (pure Rust, no OpenSSL).
//!
//! TLS trust comes from the operating system's root store (`rustls-native-certs`, which reads
//! the Windows certificate store), so a private CA installed on the machine works. Connect and
//! total timeouts are set explicitly: the AutoHotkey client had none and a hanging server
//! blocked its sampler (`docs/client-behavior.md` section 2.3).

use std::io::Read as _;
use std::time::Duration;

use crate::transport::{HttpRequest, HttpResponse, Transport, TransportError};

pub const CONNECT_TIMEOUT: Duration = Duration::from_secs(10);
/// Whole request including reading the response.
pub const TOTAL_TIMEOUT: Duration = Duration::from_secs(20);
/// Responses are small JSON documents; refuse anything beyond this.
const MAX_RESPONSE: u64 = 1024 * 1024;

#[derive(Debug, Clone)]
pub struct UreqTransport {
    agent: ureq::Agent,
    origin: String,
    max_response: u64,
}

impl UreqTransport {
    pub fn new(origin: &str) -> Self {
        Self::with_timeouts(origin, CONNECT_TIMEOUT, TOTAL_TIMEOUT)
    }

    pub fn with_timeouts(origin: &str, connect: Duration, total: Duration) -> Self {
        let agent = ureq::AgentBuilder::new()
            .timeout_connect(connect)
            .timeout(total)
            // The API never redirects; following one would send signed requests elsewhere.
            .redirects(0)
            .user_agent(concat!("wyt-service/", env!("CARGO_PKG_VERSION")))
            .build();
        Self {
            agent,
            origin: origin.trim_end_matches('/').to_owned(),
            max_response: MAX_RESPONSE,
        }
    }

    /// For the one large answer, the installer of an update.
    #[must_use]
    pub fn with_max_response(mut self, bytes: u64) -> Self {
        self.max_response = bytes;
        self
    }
}

fn to_response(resp: ureq::Response, max: u64) -> Result<HttpResponse, TransportError> {
    let status = resp.status();
    let retry_after_seconds = resp
        .header("Retry-After")
        .and_then(|v| v.trim().parse().ok());
    let mut body = Vec::new();
    resp.into_reader()
        .take(max)
        .read_to_end(&mut body)
        .map_err(|e| TransportError(format!("reading response: {e}")))?;
    Ok(HttpResponse {
        status,
        body,
        retry_after_seconds,
    })
}

impl Transport for UreqTransport {
    fn send(&mut self, req: &HttpRequest) -> Result<HttpResponse, TransportError> {
        let url = format!("{}{}", self.origin, req.path);
        let mut r = self.agent.request(req.method, &url);
        for (k, v) in &req.headers {
            r = r.set(k, v);
        }
        let result = if req.body.is_empty() && req.method == "GET" {
            r.call()
        } else {
            r.send_bytes(&req.body)
        };
        match result {
            Ok(resp) | Err(ureq::Error::Status(_, resp)) => to_response(resp, self.max_response),
            Err(ureq::Error::Transport(t)) => Err(TransportError(t.to_string())),
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::io::{Read, Write};
    use std::net::TcpListener;

    /// One-shot HTTP server: answers the first connection with `reply`, returns what it read.
    fn serve(reply: &'static str) -> (String, std::thread::JoinHandle<String>) {
        let listener = TcpListener::bind("127.0.0.1:0").unwrap();
        let origin = format!("http://{}", listener.local_addr().unwrap());
        let h = std::thread::spawn(move || {
            let (mut s, _) = listener.accept().unwrap();
            // Headers and body may arrive in separate segments: read until the body is complete.
            let mut seen = Vec::new();
            let mut buf = [0u8; 4096];
            while !(seen.windows(4).any(|w| w == b"\r\n\r\n") && seen.ends_with(b"}")) {
                let n = s.read(&mut buf).unwrap();
                if n == 0 {
                    break;
                }
                seen.extend_from_slice(&buf[..n]);
            }
            s.write_all(reply.as_bytes()).unwrap();
            String::from_utf8_lossy(&seen).into_owned()
        });
        (origin, h)
    }

    fn post(path: &str) -> HttpRequest {
        HttpRequest {
            method: "POST",
            path: path.into(),
            headers: vec![("X-WYT-Nonce".into(), "abc".into())],
            body: b"{\"a\":1}".to_vec(),
        }
    }

    #[test]
    fn sends_headers_and_body_and_parses_a_2xx() {
        let (origin, h) = serve(
            "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: 2\r\n\r\n{}",
        );
        let resp = UreqTransport::new(&origin)
            .send(&post("/wyt/v1/rx"))
            .unwrap();
        assert_eq!((resp.status, resp.body.as_slice()), (200, &b"{}"[..]));
        let seen = h.join().unwrap();
        assert!(seen.starts_with("POST /wyt/v1/rx HTTP/1.1"), "{seen}");
        assert!(seen.to_lowercase().contains("x-wyt-nonce: abc"), "{seen}");
        assert!(seen.contains("{\"a\":1}"), "{seen}");
    }

    #[test]
    fn error_statuses_are_responses_not_transport_errors() {
        let (origin, _h) = serve(
            "HTTP/1.1 429 Too Many Requests\r\nRetry-After: 30\r\nContent-Length: 4\r\n\r\nslow",
        );
        let resp = UreqTransport::new(&origin).send(&post("/v1/rx")).unwrap();
        assert_eq!(resp.status, 429);
        assert_eq!(resp.retry_after_seconds, Some(30));
        assert_eq!(resp.body, b"slow");
    }

    #[test]
    fn redirects_are_not_followed() {
        let (origin, _h) =
            serve("HTTP/1.1 302 Found\r\nLocation: http://elsewhere/\r\nContent-Length: 0\r\n\r\n");
        let resp = UreqTransport::new(&origin).send(&post("/v1/rx")).unwrap();
        assert_eq!(resp.status, 302);
    }

    #[test]
    fn connection_refused_is_a_transport_error() {
        let free = {
            let l = TcpListener::bind("127.0.0.1:0").unwrap();
            l.local_addr().unwrap()
        };
        let mut t = UreqTransport::new(&format!("http://{free}"));
        assert!(t.send(&post("/v1/rx")).is_err());
    }

    #[test]
    fn a_silent_server_times_out() {
        let listener = TcpListener::bind("127.0.0.1:0").unwrap();
        let origin = format!("http://{}", listener.local_addr().unwrap());
        let _keep = std::thread::spawn(move || {
            let (_s, _) = listener.accept().unwrap();
            std::thread::sleep(Duration::from_secs(5));
        });
        let mut t = UreqTransport::with_timeouts(
            &origin,
            Duration::from_secs(1),
            Duration::from_millis(300),
        );
        let started = std::time::Instant::now();
        assert!(t.send(&post("/v1/rx")).is_err());
        assert!(started.elapsed() < Duration::from_secs(3));
    }
}
