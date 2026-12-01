//! `wyt-helper [--pipe NAME]`: started by the service in each user session. Connects to the
//! service pipe (retrying forever, the service may not be up yet), says `Hello` and executes
//! what it is told. The dialogs are placeholders (P3-9).

use std::fs::{File, OpenOptions};
use std::time::Duration;

use wyt_helper::{hello, serve, Ended, PlaceholderUi, StreamLink};
use wyt_ipc::{AccountClaim, PIPE_NAME};

const RETRY: Duration = Duration::from_secs(2);

fn main() {
    let mut args = std::env::args().skip(1);
    let mut pipe = PIPE_NAME.to_owned();
    while let Some(a) = args.next() {
        match a.as_str() {
            "--pipe" => pipe = args.next().unwrap_or(pipe),
            "--version" => {
                println!("wyt-helper {}", env!("CARGO_PKG_VERSION"));
                return;
            }
            _ => {
                eprintln!("usage: wyt-helper [--pipe NAME]");
                std::process::exit(2);
            }
        }
    }

    // Retry until the service is up. Once connected, an ended session ends the helper: a
    // restarted service starts a fresh one, so two helpers never fight over one session.
    let mut ui = PlaceholderUi::new(platform::closer(), std::io::stderr());
    loop {
        match OpenOptions::new().read(true).write(true).open(&pipe) {
            Ok(file) => {
                run(file, &mut ui);
                return;
            }
            Err(e) => eprintln!("cannot connect to {pipe}: {e}"),
        }
        std::thread::sleep(RETRY);
    }
}

fn run<C: wyt_platform::WindowCloser>(file: File, ui: &mut PlaceholderUi<C, std::io::Stderr>) {
    let (session, account) = platform::identity();
    let hello = hello(std::process::id(), session, account);
    match serve(&mut StreamLink(file), ui, &hello) {
        Ended::Disconnected => eprintln!("service closed the pipe"),
        Ended::Failed(e) => eprintln!("pipe failed: {e}"),
    }
}

/// What the helper believes about itself (a claim; the service reads the real values from the
/// pipe client's token).
#[cfg(windows)]
mod platform {
    use super::AccountClaim;
    use wyt_platform::win::Win32Control;
    use wyt_platform::win_token::{current_session_id, Token};

    pub fn closer() -> Win32Control {
        Win32Control
    }

    pub fn identity() -> (u32, Option<AccountClaim>) {
        let account = Token::current_process()
            .and_then(|t| t.account())
            .map(|a| AccountClaim {
                sid: a.sid,
                name: a.name,
            });
        (current_session_id().unwrap_or(0), account)
    }
}

/// Development stand-in so the helper builds and runs against a fake service on Linux.
#[cfg(not(windows))]
mod platform {
    use super::AccountClaim;
    use wyt_platform::FakeDesktop;

    pub fn closer() -> FakeDesktop {
        FakeDesktop::new()
    }

    pub fn identity() -> (u32, Option<AccountClaim>) {
        (1, None)
    }
}
