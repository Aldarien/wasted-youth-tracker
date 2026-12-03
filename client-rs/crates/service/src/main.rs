//! `wyt-service`: the Windows service executable.
//!
//! ```text
//! wyt-service                      run as a Windows service (started by the SCM)
//! wyt-service --console            run in the foreground (development), Ctrl+C to stop
//! wyt-service enroll --server URL  enroll this machine; the token is read from
//!                                  --token-file FILE (deleted afterwards), the WYT_ENROLL_TOKEN
//!                                  environment variable, or one line on stdin
//! ```
//!
//! Files live in `%ProgramData%\WYT\` (override with `WYT_DATA_DIR`).

use std::io::BufRead as _;
use std::path::PathBuf;
use std::process::ExitCode;

use wyt_service::enroll::EnrollToken;
use wyt_service::{app, logging, paths};

const USAGE: &str = "usage:\n  wyt-service                       run as a Windows service\n  wyt-service --console             run in the foreground (development)\n  wyt-service enroll --server URL [--token-file FILE]\n                                    token: file, WYT_ENROLL_TOKEN, or stdin\n  wyt-service remove-filter         take the site filter's browser settings away\n  wyt-service --version";

fn main() -> ExitCode {
    let args: Vec<String> = std::env::args().skip(1).collect();
    match args.first().map(String::as_str) {
        None => run_as_service(),
        Some("--console") => run_console(),
        Some("enroll") => run_enroll(&args[1..]),
        Some("remove-filter") => run_remove_filter(),
        Some("--version") => {
            println!("wyt-service {}", env!("CARGO_PKG_VERSION"));
            ExitCode::SUCCESS
        }
        Some(_) => usage(),
    }
}

/// Takes the site filter's browser settings away (uninstall and rescue, when the service cannot
/// do it itself).
#[cfg(windows)]
fn run_remove_filter() -> ExitCode {
    use wyt_service::filter::BrowserSettings;
    let report =
        wyt_service::win_filter::WinBrowserSettings.remove(wyt_service::filter::DEFAULT_PORT);
    for line in &report {
        println!("{line}");
    }
    if report.is_empty() {
        println!("no site filter settings found");
    }
    ExitCode::SUCCESS
}

#[cfg(not(windows))]
fn run_remove_filter() -> ExitCode {
    eprintln!("the site filter settings exist only on Windows");
    ExitCode::from(2)
}

fn usage() -> ExitCode {
    eprintln!("{USAGE}");
    ExitCode::from(2)
}

#[cfg(windows)]
fn run_as_service() -> ExitCode {
    match wyt_service::win_service::run_dispatcher() {
        Ok(()) => ExitCode::SUCCESS,
        Err(e) => {
            eprintln!("could not start as a service ({e}); use --console to run in a terminal");
            ExitCode::FAILURE
        }
    }
}

#[cfg(not(windows))]
fn run_as_service() -> ExitCode {
    eprintln!("the Windows service mode is only available on Windows; use --console");
    ExitCode::from(2)
}

fn run_console() -> ExitCode {
    let dir = paths::data_dir();
    if std::fs::create_dir_all(&dir).is_ok() {
        let _ = logging::init(&dir, true);
    }
    // Tell the Windows account lookup to use this process's own account.
    std::env::set_var("WYT_CONSOLE", "1");
    // No stop signal exists in console mode: Ctrl+C ends the process. Keep the sender alive.
    let (_stop, stop_rx) = std::sync::mpsc::channel::<()>();
    let resume = std::sync::Arc::new(std::sync::atomic::AtomicBool::new(false));
    match app::run_loop(&dir, stop_rx, resume) {
        Ok(()) => ExitCode::SUCCESS,
        Err(e) => {
            eprintln!("error: {e}");
            ExitCode::FAILURE
        }
    }
}

fn run_enroll(args: &[String]) -> ExitCode {
    let mut server = None;
    let mut token_file: Option<PathBuf> = None;
    let mut it = args.iter();
    while let Some(a) = it.next() {
        match a.as_str() {
            "--server" => server = it.next().cloned(),
            "--token-file" => token_file = it.next().map(PathBuf::from),
            _ => return usage(),
        }
    }
    let Some(server) = server else {
        return usage();
    };

    let raw = match read_token(token_file.as_deref()) {
        Ok(t) => t,
        Err(e) => {
            eprintln!("error: {e}");
            return ExitCode::FAILURE;
        }
    };
    let dir = paths::data_dir();
    match app::run_enroll(&dir, &server, EnrollToken::new(raw)) {
        Ok(id) => {
            // The token is single use and must not linger on disk.
            if let Some(f) = &token_file {
                if let Err(e) = std::fs::remove_file(f) {
                    eprintln!("warning: could not delete {}: {e}", f.display());
                }
            }
            println!(
                "enrolled as device {id}; settings saved in {}",
                dir.display()
            );
            ExitCode::SUCCESS
        }
        Err(e) => {
            eprintln!("enrollment failed: {e}");
            ExitCode::FAILURE
        }
    }
}

fn read_token(file: Option<&std::path::Path>) -> Result<String, String> {
    if let Some(f) = file {
        return std::fs::read_to_string(f).map_err(|e| format!("read {}: {e}", f.display()));
    }
    if let Ok(t) = std::env::var("WYT_ENROLL_TOKEN") {
        // Do not leave it in this process's environment for children.
        std::env::remove_var("WYT_ENROLL_TOKEN");
        return Ok(t);
    }
    eprintln!("enrollment token:");
    let mut line = String::new();
    std::io::stdin()
        .lock()
        .read_line(&mut line)
        .map_err(|e| format!("read stdin: {e}"))?;
    Ok(line)
}
