//! `wyt-mockserver [--bind 127.0.0.1:8099]`: the test-only v1 API mock (see the library docs).
//! Prints `listening on <addr>` once it accepts connections; stop it by killing the process.

use std::net::TcpListener;
use std::process::ExitCode;
use std::sync::{Arc, Mutex};

use wyt_mockserver::{http, Mock};

fn main() -> ExitCode {
    let mut bind = "127.0.0.1:8099".to_owned();
    let mut args = std::env::args().skip(1);
    while let Some(a) = args.next() {
        match (a.as_str(), args.next()) {
            ("--bind", Some(v)) => bind = v,
            _ => {
                eprintln!("usage: wyt-mockserver [--bind ADDR:PORT]");
                return ExitCode::from(2);
            }
        }
    }
    let listener = match TcpListener::bind(&bind) {
        Ok(l) => l,
        Err(e) => {
            eprintln!("cannot bind {bind}: {e}");
            return ExitCode::FAILURE;
        }
    };
    println!("listening on {bind}");
    http::serve(&listener, &Arc::new(Mutex::new(Mock::new())));
    ExitCode::SUCCESS
}
