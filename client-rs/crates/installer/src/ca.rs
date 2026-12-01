//! Windows glue of the MSI custom actions: reads `CustomActionData`, runs the action from
//! the crate root and reports through the installer's message channel.
//!
//! Only the `msi.dll` calls live here; everything else is tested on any platform. The two
//! exports are called by Windows Installer as deferred, non-impersonated actions (LocalSystem).
//! They return 0 (`ERROR_SUCCESS`) or 1603 (`ERROR_INSTALL_FAILURE`), which makes the
//! installer roll back. Nothing secret is ever put in a message.

use std::panic::{catch_unwind, AssertUnwindSafe};

use wyt_service::{app, paths, uninstall::Outcome};

use crate::{enroll_action, uninstall_action, Enrolled};

type MsiHandle = u32;

const ERROR_SUCCESS: u32 = 0;
const ERROR_MORE_DATA: u32 = 234;
const ERROR_INSTALL_FAILURE: u32 = 1603;
const INSTALLMESSAGE_ERROR: i32 = 0x0100_0000;
const INSTALLMESSAGE_INFO: i32 = 0x0400_0000;
/// `MB_OK | MB_ICONERROR`
const MB_ICONERROR_OK: i32 = 0x10;

#[link(name = "msi")]
extern "system" {
    fn MsiGetPropertyW(h: MsiHandle, name: *const u16, value: *mut u16, size: *mut u32) -> u32;
    fn MsiCreateRecord(fields: u32) -> MsiHandle;
    fn MsiRecordSetStringW(record: MsiHandle, field: u32, value: *const u16) -> u32;
    fn MsiProcessMessage(h: MsiHandle, kind: i32, record: MsiHandle) -> i32;
    fn MsiCloseHandle(h: MsiHandle) -> u32;
}

fn wide(s: &str) -> Vec<u16> {
    s.encode_utf16().chain(std::iter::once(0)).collect()
}

/// The deferred action's `CustomActionData`.
fn custom_action_data(h: MsiHandle) -> Option<String> {
    let name = wide("CustomActionData");
    let mut size: u32 = 0;
    let mut empty = [0u16; 1];
    // SAFETY: valid NUL-terminated name, a 1-element buffer and a size pointer.
    let rc = unsafe { MsiGetPropertyW(h, name.as_ptr(), empty.as_mut_ptr(), &mut size) };
    match rc {
        ERROR_SUCCESS => return Some(String::new()),
        ERROR_MORE_DATA => {}
        _ => return None,
    }
    size += 1; // room for the terminating NUL
    let mut buf = vec![0u16; size as usize];
    // SAFETY: `buf` holds `size` UTF-16 units, as announced to the call.
    let rc = unsafe { MsiGetPropertyW(h, name.as_ptr(), buf.as_mut_ptr(), &mut size) };
    if rc != ERROR_SUCCESS {
        return None;
    }
    buf.truncate(size as usize);
    Some(String::from_utf16_lossy(&buf))
}

/// Send `text` to the installer log (and, for errors, to the user).
fn message(h: MsiHandle, kind: i32, text: &str) {
    let field0 = wide("[1]");
    let field1 = wide(text);
    // SAFETY: a record with one field, filled from NUL-terminated strings, then closed.
    unsafe {
        let rec = MsiCreateRecord(1);
        if rec == 0 {
            return;
        }
        MsiRecordSetStringW(rec, 0, field0.as_ptr());
        MsiRecordSetStringW(rec, 1, field1.as_ptr());
        MsiProcessMessage(h, kind, rec);
        MsiCloseHandle(rec);
    }
}

fn info(h: MsiHandle, text: &str) {
    message(h, INSTALLMESSAGE_INFO, text);
}

fn fail(h: MsiHandle, text: &str) -> u32 {
    message(h, INSTALLMESSAGE_ERROR | MB_ICONERROR_OK, text);
    ERROR_INSTALL_FAILURE
}

/// Run `body`; a panic must not unwind into Windows Installer.
fn guarded(h: MsiHandle, body: impl FnOnce() -> u32) -> u32 {
    catch_unwind(AssertUnwindSafe(body))
        .unwrap_or_else(|_| fail(h, "internal error in the installer"))
}

/// The data directory the installer must use: always `%ProgramData%\WYT`, never a developer
/// override that happens to be set in the machine environment.
fn data_dir() -> std::path::PathBuf {
    std::env::remove_var(paths::DATA_DIR_ENV);
    paths::data_dir()
}

/// Deferred custom action `WytEnroll`; `CustomActionData` is `<SERVER>|<ENROLL_TOKEN>`.
#[no_mangle]
pub extern "system" fn WytEnroll(h: MsiHandle) -> u32 {
    guarded(h, || {
        let Some(data) = custom_action_data(h) else {
            return fail(h, "could not read the installer data");
        };
        let result = enroll_action(&data, &data_dir(), |dir, server, token| {
            app::run_enroll(dir, server, token)
        });
        drop(data);
        match result {
            Ok(Enrolled::New(id)) => {
                info(h, &format!("Wasted Youth Tracker: enrolled as device {id}"));
                ERROR_SUCCESS
            }
            Ok(Enrolled::Already(id)) => {
                info(
                    h,
                    &format!("Wasted Youth Tracker: already enrolled as device {id}; key kept, token not used"),
                );
                ERROR_SUCCESS
            }
            Err(e) => fail(
                h,
                &format!("Wasted Youth Tracker could not enroll this PC: {e}"),
            ),
        }
    })
}

/// Deferred custom action `WytAuthorizeUninstall`; `CustomActionData` is `<UNINSTALL_CODE>`.
#[no_mangle]
pub extern "system" fn WytAuthorizeUninstall(h: MsiHandle) -> u32 {
    guarded(h, || {
        let code = custom_action_data(h).unwrap_or_default();
        match uninstall_action(&code, &data_dir(), app::run_authorize_uninstall) {
            Ok(Outcome::Authorized) => {
                info(
                    h,
                    "Wasted Youth Tracker: the server accepted the uninstall code",
                );
                ERROR_SUCCESS
            }
            Ok(Outcome::NotEnrolled) => {
                info(
                    h,
                    "Wasted Youth Tracker: this PC was never enrolled; no code needed",
                );
                ERROR_SUCCESS
            }
            Err(e) => fail(h, &format!("Wasted Youth Tracker was not removed: {e}")),
        }
    })
}
