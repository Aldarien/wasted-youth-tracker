//! The socket layer: a real listener, raw HTTP/1.1 over `TcpStream`.

use std::io::{Read, Write};
use std::net::{TcpListener, TcpStream};
use std::sync::{Arc, Mutex};

use wyt_mockserver::{http, Mock};

fn start() -> String {
    let listener = TcpListener::bind("127.0.0.1:0").unwrap();
    let addr = listener.local_addr().unwrap().to_string();
    let mock = Arc::new(Mutex::new(Mock::new()));
    std::thread::spawn(move || http::serve(&listener, &mock));
    addr
}

fn call(addr: &str, method: &str, target: &str, body: &str) -> (u16, String) {
    let mut s = TcpStream::connect(addr).unwrap();
    write!(
        s,
        "{method} {target} HTTP/1.1\r\nHost: x\r\nContent-Length: {}\r\n\r\n{body}",
        body.len()
    )
    .unwrap();
    let mut out = String::new();
    s.read_to_string(&mut out).unwrap();
    let status = out[9..12].parse().unwrap();
    let body = out.split_once("\r\n\r\n").unwrap().1.to_owned();
    (status, body)
}

#[test]
fn serves_health_control_and_json_errors() {
    let addr = start();
    let (st, body) = call(&addr, "GET", "/health", "");
    assert_eq!((st, body.as_str()), (200, r#"{"status":"ok"}"#));

    // Control routes answer on loopback and move the server clock.
    let (st, _) = call(&addr, "POST", "/_mock/clock", r#"{"offset":600}"#);
    assert_eq!(st, 200);
    let (st, body) = call(&addr, "GET", "/v1/config?sid=S-1", "");
    assert_eq!(st, 401);
    assert!(body.contains("signature_missing"), "{body}");

    let (st, body) = call(&addr, "GET", "/nope", "");
    assert_eq!(st, 404);
    assert!(body.contains("not_found"));

    // Requests were logged without bodies or query strings.
    let (_, state) = call(&addr, "GET", "/_mock/state", "");
    assert!(
        state.contains("/v1/config") && !state.contains("sid="),
        "{state}"
    );
}

#[test]
fn net_drop_closes_connections_without_an_answer() {
    let addr = start();
    call(&addr, "POST", "/_mock/net", r#"{"mode":"drop"}"#);
    let mut s = TcpStream::connect(&addr).unwrap();
    write!(
        s,
        "GET /health HTTP/1.1\r\nHost: x\r\nContent-Length: 0\r\n\r\n"
    )
    .unwrap();
    let mut out = String::new();
    let _ = s.read_to_string(&mut out);
    assert!(out.is_empty(), "{out}");
    call(&addr, "POST", "/_mock/net", r#"{"mode":"ok"}"#);
    assert_eq!(call(&addr, "GET", "/health", "").0, 200);
}
