//! `wyt-helper [--pipe NAME]`: started by the service in each user session. Connects to the
//! service pipe (retrying forever, the service may not be up yet), says `Hello` and executes
//! what it is told. Error windows stay off until the service sends `ShowErrors { enabled: true }`
//! (config `disable_enforcement`, P3-9.5); until then errors only go to stderr.

use std::fs::{File, OpenOptions};
use std::time::Duration;

use wyt_helper::dialog::GuiUi;
use wyt_helper::{hello, serve, Ended, StreamLink, Ui};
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
            "--probe-address" => {
                probe_address();
                return;
            }
            _ => {
                eprintln!("usage: wyt-helper [--pipe NAME | --probe-address | --version]");
                std::process::exit(2);
            }
        }
    }

    let mut ui = match platform::ui(&pipe) {
        Ok(ui) => ui,
        Err(e) => {
            eprintln!("cannot start the helper UI: {e}");
            std::process::exit(1);
        }
    };
    // Retry until the service is up. Once connected, an ended session ends the helper: a
    // restarted service starts a fresh one, so two helpers never fight over one session.
    loop {
        match OpenOptions::new().read(true).write(true).open(&pipe) {
            Ok(file) => {
                run(file, ui.as_mut());
                return;
            }
            Err(e) => eprintln!("cannot connect to {pipe}: {e}"),
        }
        std::thread::sleep(RETRY);
    }
}

/// Diagnostic for "sites are not recognised": shows what UI Automation sees in the browser window that is
/// in front five seconds after the start.
fn probe_address() {
    #[cfg(windows)]
    {
        println!("Click the browser window now; reading it in 5 seconds...");
        for line in wyt_helper::address::probe_foreground() {
            println!("{line}");
        }
    }
    #[cfg(not(windows))]
    println!("--probe-address needs Windows");
}

fn run(file: File, ui: &mut dyn Ui) {
    let (session, account) = platform::identity();
    let hello = hello(std::process::id(), session, account);
    match serve(&mut StreamLink(file), ui, &hello) {
        Ended::Disconnected => eprintln!("service closed the pipe"),
        Ended::Failed(e) => eprintln!("pipe failed: {e}"),
    }
}

fn log_line(text: &str) {
    eprintln!("helper: {text}");
}

/// What the helper believes about itself (a claim; the service reads the real values from the
/// pipe client's token).
#[cfg(windows)]
mod platform {
    use super::{log_line, AccountClaim, GuiUi, Ui};
    use wyt_helper::win::{BeepSounder, Win32Surface};
    use wyt_platform::win::Win32Control;
    use wyt_platform::win_token::{current_session_id, Token};

    pub fn ui(pipe: &str) -> Result<Box<dyn Ui>, String> {
        // The button opens a connection of its own: the main one is busy reading, and a second
        // operation on a synchronous pipe handle would wait for it.
        let pipe = pipe.to_owned();
        wyt_helper::win::set_request_hook(Box::new(move || {
            if let Err(e) = wyt_helper::send_time_request(&pipe) {
                log_line(&format!("could not ask for more time: {e}"));
            }
        }));
        Ok(Box::new(GuiUi {
            surface: Win32Surface::start()?,
            sounder: BeepSounder::start(),
            closer: Win32Control,
            observer: Box::new(wyt_helper::win::Win32Observer),
            show_errors: false,
            log: Box::new(log_line),
        }))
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
    use super::{log_line, AccountClaim, GuiUi, Ui};
    use wyt_helper::dialog::{LogSurface, Silent};
    use wyt_platform::FakeDesktop;

    pub fn ui(_pipe: &str) -> Result<Box<dyn Ui>, String> {
        Ok(Box::new(GuiUi {
            surface: LogSurface(std::io::stderr()),
            sounder: Silent,
            closer: FakeDesktop::new(),
            observer: Box::new(FakeDesktop::new()),
            show_errors: false,
            log: Box::new(log_line),
        }))
    }

    pub fn identity() -> (u32, Option<AccountClaim>) {
        (1, None)
    }
}
