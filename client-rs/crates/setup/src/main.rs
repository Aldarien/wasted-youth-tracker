// A double-clicked setup program has no console: errors go to a message box on Windows.
#![cfg_attr(windows, windows_subsystem = "windows")]

use std::path::PathBuf;
use std::process::Command;
use std::time::{SystemTime, UNIX_EPOCH};

use wyt_setup::{
    allowed_args, explain, is_silent, msiexec_args, payload, run_folder_name, run_with_msi,
};

fn main() {
    let args: Vec<String> = std::env::args().skip(1).collect();
    let silent = is_silent(&args);
    let code = match run(&args) {
        Ok(code) => {
            if let Some(text) = explain(code) {
                if !silent && code != 1602 {
                    show("Wasted Youth Tracker setup", &text);
                }
            }
            code
        }
        Err(text) => {
            if !silent {
                show("Wasted Youth Tracker setup", &text);
            }
            1
        }
    };
    std::process::exit(code);
}

fn run(args: &[String]) -> Result<i32, String> {
    let extra = allowed_args(args)?;
    let msi = payload::MSI.ok_or("This setup file was built without the installer inside it. Download the setup file again from the server.")?;
    // %ProgramData%, not a temp folder: an ordinary user can create files there but cannot change
    // or delete the files an administrator wrote, so the MSI cannot be swapped between unpacking
    // it and msiexec reading it. (Not verified on Windows yet: see docs/client-installer.md.)
    let base = std::env::var_os("ProgramData")
        .map(PathBuf::from)
        .unwrap_or_else(std::env::temp_dir);
    let nanos = SystemTime::now()
        .duration_since(UNIX_EPOCH)
        .map(|d| d.as_nanos())
        .unwrap_or(0);
    let name = run_folder_name(std::process::id(), nanos);
    run_with_msi(msi, &base, &name, |path| {
        let system = std::env::var_os("SystemRoot")
            .map(PathBuf::from)
            .unwrap_or_else(|| PathBuf::from("C:\\Windows"));
        let msiexec = system.join("System32").join("msiexec.exe");
        let status = Command::new(msiexec)
            .args(msiexec_args(path, &extra))
            .status()?;
        Ok(status.code().unwrap_or(1))
    })
}

#[cfg(windows)]
fn show(title: &str, text: &str) {
    #[link(name = "user32")]
    extern "system" {
        fn MessageBoxW(hwnd: isize, text: *const u16, caption: *const u16, kind: u32) -> i32;
    }
    let wide = |s: &str| {
        s.encode_utf16()
            .chain(std::iter::once(0))
            .collect::<Vec<u16>>()
    };
    let (t, c) = (wide(text), wide(title));
    // MB_OK | MB_ICONERROR
    // SAFETY: both buffers are NUL terminated and live until the call returns.
    unsafe {
        MessageBoxW(0, t.as_ptr(), c.as_ptr(), 0x10);
    }
}

#[cfg(not(windows))]
fn show(title: &str, text: &str) {
    eprintln!("{title}: {text}");
}
