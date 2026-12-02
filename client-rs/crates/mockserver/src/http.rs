//! Minimal HTTP/1.1 front end on `std::net`: one thread per connection, `Connection: close`,
//! bodies by `Content-Length` only (which is what `ureq` sends). Plain HTTP; the checks run on
//! loopback.

use std::io::{BufRead, BufReader, Read, Write};
use std::net::{IpAddr, TcpListener, TcpStream};
use std::sync::{Arc, Mutex};
use std::time::{SystemTime, UNIX_EPOCH};

use serde_json::Value;

use crate::{Mock, Request, Response};

const MAX_BODY: usize = 256 * 1024;

pub fn unix_now() -> i64 {
    SystemTime::now()
        .duration_since(UNIX_EPOCH)
        .map_or(0, |d| i64::try_from(d.as_secs()).unwrap_or(i64::MAX))
}

/// Read one request from `stream`. `None` for anything malformed or too big.
fn read_request(stream: &TcpStream) -> Option<Request> {
    let mut r = BufReader::new(stream);
    let mut line = String::new();
    r.read_line(&mut line).ok()?;
    let mut parts = line.split_whitespace();
    let method = parts.next()?.to_owned();
    let target = parts.next()?.to_owned();
    let mut headers = Vec::new();
    let mut len = 0usize;
    loop {
        let mut h = String::new();
        r.read_line(&mut h).ok()?;
        let h = h.trim_end();
        if h.is_empty() {
            break;
        }
        let (k, v) = h.split_once(':')?;
        if k.eq_ignore_ascii_case("content-length") {
            len = v.trim().parse().ok()?;
        }
        headers.push((k.trim().to_owned(), v.trim().to_owned()));
    }
    if len > MAX_BODY {
        return None;
    }
    let mut body = vec![0u8; len];
    r.read_exact(&mut body).ok()?;
    Some(Request {
        method,
        target,
        headers,
        body,
    })
}

fn write_response(mut stream: &TcpStream, res: &Response) {
    let body = res.body.to_string();
    let _ = write!(
        stream,
        "HTTP/1.1 {} X\r\nContent-Type: application/json; charset=utf-8\r\nContent-Length: {}\r\nConnection: close\r\n\r\n{body}",
        res.status,
        body.len()
    );
}

fn serve_one(stream: &TcpStream, mock: &Mutex<Mock>) {
    let Some(req) = read_request(stream) else {
        write_response(
            stream,
            &Response {
                status: 400,
                body: serde_json::json!({"error": {"code": "invalid_request", "message": "bad request"}}),
            },
        );
        return;
    };
    let loopback = stream
        .peer_addr()
        .is_ok_and(|a| a.ip() == IpAddr::from([127, 0, 0, 1]) || a.ip().is_loopback());
    let mut m = mock
        .lock()
        .unwrap_or_else(std::sync::PoisonError::into_inner);
    if !req.target.starts_with("/_mock/") && matches!(m.net.as_str(), "drop" | "hang") {
        let hang = m.net == "hang";
        drop(m);
        if hang {
            std::thread::sleep(std::time::Duration::from_secs(30));
        }
        return; // the connection is closed without an answer
    }
    let now = unix_now() + m.clock_offset;
    let path = req.target.split('?').next().unwrap_or("");
    let res = if path.starts_with("/_mock/") {
        if loopback {
            let body: Value = serde_json::from_slice(&req.body).unwrap_or(Value::Null);
            m.control(now, &req.method, path, &body)
        } else {
            Response {
                status: 403,
                body: serde_json::json!({"error": {"code": "forbidden", "message": "loopback only"}}),
            }
        }
    } else {
        m.handle(now, &req)
    };
    drop(m);
    write_response(stream, &res);
}

/// Serve forever on `listener`.
pub fn serve(listener: &TcpListener, mock: &Arc<Mutex<Mock>>) {
    for stream in listener.incoming().flatten() {
        let mock = Arc::clone(mock);
        std::thread::spawn(move || {
            let _ = stream.set_read_timeout(Some(std::time::Duration::from_secs(10)));
            serve_one(&stream, &mock);
        });
    }
}
