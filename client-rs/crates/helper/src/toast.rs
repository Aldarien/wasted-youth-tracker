//! Windows notifications ("toasts") for the notices the child only needs to read. A program that
//! is not installed through a package needs an app id registered under
//! `HKCU\Software\Classes\AppUserModelId` so that Windows shows a toast for it and names it.
//! The caller falls back to a window when this fails.

use windows::core::HSTRING;
use windows::Data::Xml::Dom::XmlDocument;
use windows::Win32::System::Com::{CoInitializeEx, COINIT_MULTITHREADED};
use windows::UI::Notifications::{ToastNotification, ToastNotificationManager};

/// The app id of the helper's toasts.
const APP_ID: &str = "WastedYouthTracker.Helper";
const APP_NAME: &str = "Wasted Youth Tracker";

/// Shows a toast. Runs on a thread of its own, so the caller never waits for it, and reports what
/// went wrong only until the toast was handed to Windows.
pub fn show(title: &str, text: &str) -> Result<(), String> {
    let xml = crate::dialog::toast_xml(title, text);
    let (tx, rx) = std::sync::mpsc::channel();
    std::thread::Builder::new()
        .name("wyt-toast".into())
        .spawn(move || {
            let _ = tx.send(show_now(&xml));
        })
        .map_err(|e| e.to_string())?;
    rx.recv_timeout(std::time::Duration::from_secs(5))
        .map_err(|_| "the notification did not start in time".to_owned())?
}

fn show_now(xml: &str) -> Result<(), String> {
    // SAFETY: COM initialisation of this short-lived thread; a repeated or changed mode is fine.
    unsafe {
        let _ = CoInitializeEx(None, COINIT_MULTITHREADED);
    }
    register_app_id()?;
    let err = |what: &str, e: windows::core::Error| format!("{what}: {e}");
    let doc = XmlDocument::new().map_err(|e| err("XmlDocument", e))?;
    doc.LoadXml(&HSTRING::from(xml))
        .map_err(|e| err("LoadXml", e))?;
    let toast = ToastNotification::CreateToastNotification(&doc)
        .map_err(|e| err("CreateToastNotification", e))?;
    let notifier = ToastNotificationManager::CreateToastNotifierWithId(&HSTRING::from(APP_ID))
        .map_err(|e| err("CreateToastNotifierWithId", e))?;
    notifier.Show(&toast).map_err(|e| err("Show", e))
}

/// Registers the app id (once per helper process) with the name Windows shows on the toast.
fn register_app_id() -> Result<(), String> {
    use std::os::windows::process::CommandExt;
    use std::sync::OnceLock;
    static DONE: OnceLock<Result<(), String>> = OnceLock::new();
    DONE.get_or_init(|| {
        const CREATE_NO_WINDOW: u32 = 0x0800_0000;
        let key = format!(r"HKCU\Software\Classes\AppUserModelId\{APP_ID}");
        let status = std::process::Command::new("reg.exe")
            .args([
                "add",
                &key,
                "/v",
                "DisplayName",
                "/t",
                "REG_SZ",
                "/d",
                APP_NAME,
                "/f",
            ])
            .creation_flags(CREATE_NO_WINDOW)
            .output()
            .map_err(|e| format!("reg.exe: {e}"))?;
        status
            .status
            .success()
            .then_some(())
            .ok_or_else(|| "the notification app id could not be registered".to_owned())
    })
    .clone()
}
