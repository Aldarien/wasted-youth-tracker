//! The proxy: HTTP requests and `CONNECT` tunnels (HTTPS) of the browsers, decided by host.
//!
//! For HTTPS only the host is visible (the traffic stays encrypted end to end), so a rule with a
//! path (`youtube.com/shorts`) cannot be applied to a tunnel; plain HTTP shows the path too.
//! A refused tunnel gets `403`, a refused plain request a short page that says why.

use std::io::{self, Read, Write};
use std::net::{Shutdown, SocketAddr, TcpListener, TcpStream, ToSocketAddrs};
use std::sync::atomic::{AtomicBool, AtomicUsize, Ordering};
use std::sync::Arc;
use std::thread::JoinHandle;
use std::time::Duration;

use super::{Decision, FilterState, PeerResolver};

/// A request head longer than this is refused.
const MAX_HEAD: usize = 16 * 1024;
/// Connections handled at the same moment; more are dropped (the browser retries).
const MAX_CONNECTIONS: usize = 512;
const HEAD_TIMEOUT: Duration = Duration::from_secs(15);
const CONNECT_TIMEOUT: Duration = Duration::from_secs(10);

const BLOCKED_PAGE: &str =
    "<!doctype html><html><head><meta charset=\"utf-8\"><title>Blocked</title></head>\
<body style=\"font-family:sans-serif;margin:3em\"><h1>This site is blocked</h1>\
<p>A parent has blocked this site on this PC.</p></body></html>";

/// A running proxy. Dropping it (or [`Proxy::stop`]) ends the accept loop; connections that are
/// open finish by themselves.
#[derive(Debug)]
pub struct Proxy {
    addr: SocketAddr,
    stop: Arc<AtomicBool>,
    thread: Option<JoinHandle<()>>,
}

impl Proxy {
    /// Listens on `127.0.0.1:port` (0: any free port, for tests).
    pub fn start(
        state: Arc<FilterState>,
        peers: Arc<dyn PeerResolver>,
        port: u16,
    ) -> io::Result<Self> {
        let listener = TcpListener::bind(("127.0.0.1", port))?;
        let addr = listener.local_addr()?;
        let stop = Arc::new(AtomicBool::new(false));
        let flag = stop.clone();
        let thread = std::thread::Builder::new()
            .name("wyt-proxy".into())
            .spawn(move || accept_loop(&listener, &state, &peers, addr.port(), &flag))?;
        Ok(Self {
            addr,
            stop,
            thread: Some(thread),
        })
    }

    pub fn addr(&self) -> SocketAddr {
        self.addr
    }

    pub fn stop(&mut self) {
        self.stop.store(true, Ordering::SeqCst);
        // Wake the accept call.
        let _ = TcpStream::connect_timeout(&self.addr, Duration::from_secs(1));
        if let Some(t) = self.thread.take() {
            let _ = t.join();
        }
    }
}

impl Drop for Proxy {
    fn drop(&mut self) {
        self.stop();
    }
}

fn accept_loop(
    listener: &TcpListener,
    state: &Arc<FilterState>,
    peers: &Arc<dyn PeerResolver>,
    port: u16,
    stop: &AtomicBool,
) {
    let active = Arc::new(AtomicUsize::new(0));
    for conn in listener.incoming() {
        if stop.load(Ordering::SeqCst) {
            break;
        }
        let Ok(client) = conn else {
            // A failed accept (out of handles, reset): go on, never leave the browsers without a proxy.
            std::thread::sleep(Duration::from_millis(50));
            continue;
        };
        if active.fetch_add(1, Ordering::SeqCst) >= MAX_CONNECTIONS {
            active.fetch_sub(1, Ordering::SeqCst);
            continue;
        }
        let (state, peers, counter) = (state.clone(), peers.clone(), active.clone());
        let spawned = std::thread::Builder::new()
            .name("wyt-conn".into())
            .spawn(move || {
                let _ = handle(client, &state, peers.as_ref(), port);
                counter.fetch_sub(1, Ordering::SeqCst);
            });
        if spawned.is_err() {
            // The closure (and its counter decrement) never ran.
            active.fetch_sub(1, Ordering::SeqCst);
            std::thread::sleep(Duration::from_millis(50));
        }
    }
}

/// A parsed request head.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct Request {
    pub method: String,
    pub target: String,
    pub version: String,
    pub headers: Vec<(String, String)>,
}

/// Parses a request head (everything up to the empty line). `None` when it is not one.
pub fn parse_request(head: &[u8]) -> Option<Request> {
    let text = std::str::from_utf8(head).ok()?;
    let mut lines = text.split("\r\n");
    let first = lines.next()?;
    let mut parts = first.split(' ');
    let (method, target, version) = (parts.next()?, parts.next()?, parts.next()?);
    if parts.next().is_some() || !version.starts_with("HTTP/") || method.is_empty() {
        return None;
    }
    let headers = lines
        .take_while(|l| !l.is_empty())
        .filter_map(|l| l.split_once(':'))
        .map(|(k, v)| (k.trim().to_owned(), v.trim().to_owned()))
        .collect();
    Some(Request {
        method: method.to_owned(),
        target: target.to_owned(),
        version: version.to_owned(),
        headers,
    })
}

/// `host:port`, `[v6]:port` or a bare host, as `(host, port)`.
pub fn split_authority(authority: &str, default_port: u16) -> Option<(String, u16)> {
    let authority = authority.rsplit('@').next()?;
    if let Some(rest) = authority.strip_prefix('[') {
        let (host, tail) = rest.split_once(']')?;
        let port = match tail.strip_prefix(':') {
            Some(p) => p.parse().ok()?,
            None if tail.is_empty() => default_port,
            None => return None,
        };
        return Some((host.to_owned(), port));
    }
    match authority.rsplit_once(':') {
        Some((host, port)) if !host.is_empty() => Some((host.to_owned(), port.parse().ok()?)),
        Some(_) => None,
        None if !authority.is_empty() => Some((authority.to_owned(), default_port)),
        None => None,
    }
}

/// An absolute-form target `http://host[:port]/path?query` as `(host, port, path-and-query)`.
pub fn split_absolute(target: &str) -> Option<(String, u16, String)> {
    let rest = target.strip_prefix("http://")?;
    let (authority, path) = match rest.find(['/', '?']) {
        Some(i) if rest.as_bytes()[i] == b'/' => (&rest[..i], rest[i..].to_owned()),
        Some(i) => (&rest[..i], format!("/{}", &rest[i..])),
        None => (rest, "/".to_owned()),
    };
    let (host, port) = split_authority(authority, 80)?;
    Some((host, port, path))
}

/// The head to send to the origin server: origin-form target, one request per connection.
pub fn origin_head(req: &Request, path: &str) -> Vec<u8> {
    let mut out = format!("{} {} HTTP/1.1\r\n", req.method, path);
    for (k, v) in &req.headers {
        let lower = k.to_ascii_lowercase();
        if matches!(
            lower.as_str(),
            "proxy-connection" | "connection" | "proxy-authorization" | "keep-alive"
        ) {
            continue;
        }
        out.push_str(&format!("{k}: {v}\r\n"));
    }
    out.push_str("Connection: close\r\n\r\n");
    out.into_bytes()
}

/// Reads up to the end of the head; returns the head (with the final empty line) and whatever
/// came after it in the same reads.
fn read_head(stream: &mut TcpStream) -> io::Result<(Vec<u8>, Vec<u8>)> {
    stream.set_read_timeout(Some(HEAD_TIMEOUT))?;
    let mut buf = Vec::with_capacity(2048);
    let mut chunk = [0u8; 2048];
    loop {
        let n = stream.read(&mut chunk)?;
        if n == 0 {
            return Err(io::ErrorKind::UnexpectedEof.into());
        }
        buf.extend_from_slice(&chunk[..n]);
        if let Some(end) = buf.windows(4).position(|w| w == b"\r\n\r\n") {
            let rest = buf.split_off(end + 4);
            return Ok((buf, rest));
        }
        if buf.len() > MAX_HEAD {
            return Err(io::Error::new(
                io::ErrorKind::InvalidData,
                "request head too long",
            ));
        }
    }
}

fn respond(stream: &mut TcpStream, status: &str, extra: &str, body: &str) -> io::Result<()> {
    write!(
        stream,
        "HTTP/1.1 {status}\r\n{extra}Content-Length: {}\r\nConnection: close\r\n\r\n{body}",
        body.len()
    )?;
    stream.flush()
}

fn connect_upstream(host: &str, port: u16) -> io::Result<TcpStream> {
    let mut last = io::Error::new(io::ErrorKind::NotFound, "no address");
    for addr in (host, port).to_socket_addrs()? {
        match TcpStream::connect_timeout(&addr, CONNECT_TIMEOUT) {
            Ok(s) => return Ok(s),
            Err(e) => last = e,
        }
    }
    Err(last)
}

/// Copies both ways until either side ends.
fn pipe(client: TcpStream, upstream: TcpStream) {
    let (Ok(mut c_in), Ok(mut u_in)) = (client.try_clone(), upstream.try_clone()) else {
        return;
    };
    let (mut c_out, mut u_out) = (client, upstream);
    let up = std::thread::Builder::new()
        .name("wyt-pipe".into())
        .spawn(move || {
            let _ = io::copy(&mut c_in, &mut u_out);
            let _ = u_out.shutdown(Shutdown::Write);
        });
    let _ = io::copy(&mut u_in, &mut c_out);
    let _ = c_out.shutdown(Shutdown::Write);
    if let Ok(t) = up {
        let _ = t.join();
    }
}

fn handle(
    mut client: TcpStream,
    state: &Arc<FilterState>,
    peers: &dyn PeerResolver,
    port: u16,
) -> io::Result<()> {
    let _ = client.set_nodelay(true);
    let session = client
        .peer_addr()
        .ok()
        .and_then(|peer| peers.session_of(peer, port));
    let (head, rest) = read_head(&mut client)?;
    let Some(req) = parse_request(&head) else {
        return respond(&mut client, "400 Bad Request", "", "");
    };
    client.set_read_timeout(None)?;

    if req.method.eq_ignore_ascii_case("CONNECT") {
        let Some((host, target_port)) = split_authority(&req.target, 443) else {
            return respond(&mut client, "400 Bad Request", "", "");
        };
        if let Decision::Block { sid } = state.decide(session, &host, None) {
            if state.first_time(&format!("{sid}|{host}")) {
                log::info!("site filter: {host} refused for {sid}");
            }
            return respond(&mut client, "403 Forbidden", "X-WYT: blocked\r\n", "");
        }
        // Not a way back into the proxy itself.
        if target_port == port && (host == "127.0.0.1" || host.eq_ignore_ascii_case("localhost")) {
            return respond(&mut client, "403 Forbidden", "", "");
        }
        let mut upstream = match connect_upstream(&host, target_port) {
            Ok(u) => u,
            Err(_) => return respond(&mut client, "502 Bad Gateway", "", ""),
        };
        client.write_all(b"HTTP/1.1 200 Connection Established\r\n\r\n")?;
        client.flush()?;
        if !rest.is_empty() {
            upstream.write_all(&rest)?;
        }
        pipe(client, upstream);
        return Ok(());
    }

    let Some((host, target_port, path)) = split_absolute(&req.target) else {
        // Not a proxy request (a program that talks to the proxy port directly).
        return respond(&mut client, "400 Bad Request", "", "");
    };
    let path_only = path.split(['?', '#']).next().unwrap_or("/");
    if let Decision::Block { sid } = state.decide(session, &host, Some(path_only)) {
        if state.first_time(&format!("{sid}|{host}{path_only}")) {
            log::info!("site filter: http://{host}{path_only} refused for {sid}");
        }
        return respond(
            &mut client,
            "403 Forbidden",
            "Content-Type: text/html; charset=utf-8\r\nX-WYT: blocked\r\n",
            BLOCKED_PAGE,
        );
    }
    let mut upstream = match connect_upstream(&host, target_port) {
        Ok(u) => u,
        Err(_) => return respond(&mut client, "502 Bad Gateway", "", ""),
    };
    upstream.write_all(&origin_head(&req, &path))?;
    if !rest.is_empty() {
        upstream.write_all(&rest)?;
    }
    pipe(client, upstream);
    Ok(())
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::collections::BTreeMap;
    use wyt_core::access::Access;

    #[test]
    fn requests_are_parsed() {
        let r = parse_request(b"CONNECT www.example.com:443 HTTP/1.1\r\nHost: www.example.com:443\r\nProxy-Connection: keep-alive\r\n\r\n").unwrap();
        assert_eq!(
            (r.method.as_str(), r.target.as_str()),
            ("CONNECT", "www.example.com:443")
        );
        assert_eq!(r.headers.len(), 2);
        assert!(parse_request(b"nonsense\r\n\r\n").is_none());
        assert!(parse_request(b"GET / HTTP/1.1 extra\r\n\r\n").is_none());
        assert!(parse_request(b"GET /\r\n\r\n").is_none());
    }

    #[test]
    fn authorities_and_absolute_targets_are_split() {
        assert_eq!(
            split_authority("a.com:8443", 443),
            Some(("a.com".into(), 8443))
        );
        assert_eq!(split_authority("a.com", 80), Some(("a.com".into(), 80)));
        assert_eq!(split_authority("[::1]:443", 80), Some(("::1".into(), 443)));
        assert_eq!(split_authority("[::1]", 80), Some(("::1".into(), 80)));
        assert_eq!(
            split_authority("u:p@a.com:81", 80),
            Some(("a.com".into(), 81))
        );
        assert_eq!(split_authority("a.com:x", 80), None);
        assert_eq!(split_authority(":80", 80), None);
        assert_eq!(
            split_absolute("http://a.com/x/y?q=1"),
            Some(("a.com".into(), 80, "/x/y?q=1".into()))
        );
        assert_eq!(
            split_absolute("http://a.com:8080"),
            Some(("a.com".into(), 8080, "/".into()))
        );
        assert_eq!(
            split_absolute("http://a.com?q=1"),
            Some(("a.com".into(), 80, "/?q=1".into()))
        );
        assert_eq!(split_absolute("/just/a/path"), None);
        assert_eq!(split_absolute("https://a.com/"), None);
    }

    #[test]
    fn the_origin_head_drops_proxy_headers_and_closes_after_one_request() {
        let r = parse_request(b"GET http://a.com/x HTTP/1.1\r\nHost: a.com\r\nProxy-Connection: keep-alive\r\nConnection: keep-alive\r\nAccept: */*\r\n\r\n").unwrap();
        let head = String::from_utf8(origin_head(&r, "/x")).unwrap();
        assert_eq!(
            head,
            "GET /x HTTP/1.1\r\nHost: a.com\r\nAccept: */*\r\nConnection: close\r\n\r\n"
        );
    }

    struct Fixed(Option<u32>);
    impl PeerResolver for Fixed {
        fn session_of(&self, _: SocketAddr, _: u16) -> Option<u32> {
            self.0
        }
    }

    fn proxy(session: Option<u32>, block: &[&str]) -> Proxy {
        let state = FilterState::new();
        state.set_sessions(BTreeMap::from([(3, "KID".to_owned())]));
        state.set_access(
            "KID",
            Access {
                block_sites: block.iter().map(|s| (*s).to_owned()).collect(),
                ..Access::default()
            },
        );
        Proxy::start(state, Arc::new(Fixed(session)), 0).unwrap()
    }

    /// Sends `request` to the proxy and returns everything it answers until it closes.
    fn ask(p: &Proxy, request: &str) -> String {
        let mut s = TcpStream::connect(p.addr()).unwrap();
        s.set_read_timeout(Some(Duration::from_secs(5))).unwrap();
        s.write_all(request.as_bytes()).unwrap();
        let mut out = Vec::new();
        let _ = s.read_to_end(&mut out);
        String::from_utf8_lossy(&out).into_owned()
    }

    /// A server that answers one connection with `reply` after reading the request head, and
    /// remembers what it received.
    fn origin(reply: &'static str) -> (u16, std::sync::mpsc::Receiver<String>) {
        let listener = TcpListener::bind("127.0.0.1:0").unwrap();
        let port = listener.local_addr().unwrap().port();
        let (tx, rx) = std::sync::mpsc::channel();
        std::thread::spawn(move || {
            if let Ok((mut c, _)) = listener.accept() {
                let mut buf = vec![0u8; 4096];
                let n = c.read(&mut buf).unwrap_or(0);
                let _ = tx.send(String::from_utf8_lossy(&buf[..n]).into_owned());
                let _ = c.write_all(reply.as_bytes());
            }
        });
        (port, rx)
    }

    #[test]
    fn a_blocked_tunnel_is_refused_and_never_reaches_the_origin() {
        let (port, got) = origin("HELLO");
        let p = proxy(Some(3), &["127.0.0.1"]);
        let answer = ask(
            &p,
            &format!("CONNECT 127.0.0.1:{port} HTTP/1.1\r\nHost: x\r\n\r\n"),
        );
        assert!(answer.starts_with("HTTP/1.1 403"), "{answer}");
        assert!(answer.contains("X-WYT: blocked"));
        assert!(
            got.recv_timeout(Duration::from_millis(300)).is_err(),
            "the origin was contacted"
        );
    }

    #[test]
    fn an_allowed_tunnel_carries_the_bytes_both_ways() {
        let (port, got) = origin("HELLO FROM ORIGIN");
        let p = proxy(Some(3), &["tiktok.com"]);
        let answer = ask(
            &p,
            &format!("CONNECT 127.0.0.1:{port} HTTP/1.1\r\nHost: x\r\n\r\nPING"),
        );
        assert!(
            answer.starts_with("HTTP/1.1 200 Connection Established"),
            "{answer}"
        );
        assert!(answer.ends_with("HELLO FROM ORIGIN"), "{answer}");
        assert_eq!(got.recv_timeout(Duration::from_secs(3)).unwrap(), "PING");
    }

    #[test]
    fn connections_of_unknown_programs_and_other_accounts_pass() {
        for session in [None, Some(1)] {
            let (port, _got) = origin("HELLO");
            let p = proxy(session, &["127.0.0.1"]);
            let answer = ask(
                &p,
                &format!("CONNECT 127.0.0.1:{port} HTTP/1.1\r\nHost: x\r\n\r\n"),
            );
            assert!(answer.starts_with("HTTP/1.1 200"), "{session:?}: {answer}");
        }
    }

    #[test]
    fn plain_http_is_filtered_by_host_and_by_path() {
        let p = proxy(Some(3), &["127.0.0.1/secret"]);
        let blocked = ask(
            &p,
            "GET http://127.0.0.1:9/secret/page?x=1 HTTP/1.1\r\nHost: 127.0.0.1:9\r\n\r\n",
        );
        assert!(blocked.starts_with("HTTP/1.1 403"), "{blocked}");
        assert!(
            blocked.contains("This site is blocked"),
            "a page that says why"
        );

        // Another path of the same host is forwarded, as an origin-form request.
        let (port, got) = origin("HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nOK");
        let allowed = ask(
            &p,
            &format!("GET http://127.0.0.1:{port}/open?x=1 HTTP/1.1\r\nHost: 127.0.0.1:{port}\r\nProxy-Connection: keep-alive\r\n\r\n"),
        );
        assert!(allowed.starts_with("HTTP/1.1 200 OK"), "{allowed}");
        let seen = got.recv_timeout(Duration::from_secs(3)).unwrap();
        assert!(seen.starts_with("GET /open?x=1 HTTP/1.1\r\n"), "{seen}");
        assert!(
            seen.contains("Connection: close") && !seen.contains("Proxy-Connection"),
            "{seen}"
        );
    }

    #[test]
    fn nonsense_and_requests_that_are_not_for_a_proxy_get_400() {
        let p = proxy(Some(3), &[]);
        assert!(ask(&p, "garbage\r\n\r\n").starts_with("HTTP/1.1 400"));
        assert!(ask(&p, "GET /plain HTTP/1.1\r\nHost: x\r\n\r\n").starts_with("HTTP/1.1 400"));
    }

    #[test]
    fn a_tunnel_to_nowhere_is_a_bad_gateway_and_the_proxy_keeps_serving() {
        let p = proxy(Some(3), &[]);
        let dead = TcpListener::bind("127.0.0.1:0")
            .unwrap()
            .local_addr()
            .unwrap()
            .port();
        let answer = ask(
            &p,
            &format!("CONNECT 127.0.0.1:{dead} HTTP/1.1\r\nHost: x\r\n\r\n"),
        );
        assert!(answer.starts_with("HTTP/1.1 502"), "{answer}");
        assert!(ask(&p, "garbage\r\n\r\n").starts_with("HTTP/1.1 400"));
    }

    #[test]
    fn it_does_not_tunnel_back_into_itself() {
        let p = proxy(Some(3), &[]);
        let answer = ask(
            &p,
            &format!(
                "CONNECT 127.0.0.1:{} HTTP/1.1\r\nHost: x\r\n\r\n",
                p.addr().port()
            ),
        );
        assert!(answer.starts_with("HTTP/1.1 403"), "{answer}");
    }

    #[test]
    fn stopping_ends_the_accept_loop() {
        let mut p = proxy(Some(3), &[]);
        let addr = p.addr();
        p.stop();
        assert!(TcpStream::connect_timeout(&addr, Duration::from_millis(300)).is_err());
    }
}
