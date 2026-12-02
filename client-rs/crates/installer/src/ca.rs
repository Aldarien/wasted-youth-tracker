//! Windows glue of the MSI custom actions: reads installer properties, runs the action from
//! the crate root and reports through the installer's message channel.
//!
//! Only the `msi.dll` and token calls live here; everything else is tested on any platform.
//! `WytEnroll` and `WytAuthorizeUninstall` are IMMEDIATE actions (they read the hidden secret
//! properties with `MsiGetProperty`; a deferred action's `CustomActionData` is logged in clear
//! text). `WytUndoEnroll` is a deferred rollback action without data, run as LocalSystem; the
//! data folder lock-down `WytSecureDataDir` is deferred too. Failures return 1603
//! (`ERROR_INSTALL_FAILURE`), which makes the installer stop and roll back. Nothing secret is
//! ever put in a message.

use std::panic::{catch_unwind, AssertUnwindSafe};

use std::time::Duration;

use wyt_service::{app, http::UreqTransport, paths, uninstall::Outcome};

use crate::{enroll_action, friendly, undo_enrollment, uninstall_action, Enrolled};

type MsiHandle = u32;

const ERROR_SUCCESS: u32 = 0;
const ERROR_MORE_DATA: u32 = 234;
const ERROR_INSTALL_FAILURE: u32 = 1603;
const INSTALLMESSAGE_ERROR: i32 = 0x0100_0000;
const INSTALLMESSAGE_INFO: i32 = 0x0400_0000;
/// `MB_OK | MB_ICONERROR`
const MB_ICONERROR_OK: i32 = 0x10;
const TOKEN_QUERY: u32 = 0x0008;
/// `TOKEN_INFORMATION_CLASS::TokenElevation`
const TOKEN_ELEVATION_CLASS: i32 = 20;

#[link(name = "msi")]
extern "system" {
    fn MsiGetPropertyW(h: MsiHandle, name: *const u16, value: *mut u16, size: *mut u32) -> u32;
    fn MsiSetPropertyW(h: MsiHandle, name: *const u16, value: *const u16) -> u32;
    fn MsiCreateRecord(fields: u32) -> MsiHandle;
    fn MsiRecordSetStringW(record: MsiHandle, field: u32, value: *const u16) -> u32;
    fn MsiProcessMessage(h: MsiHandle, kind: i32, record: MsiHandle) -> i32;
    fn MsiCloseHandle(h: MsiHandle) -> u32;
}

#[link(name = "advapi32")]
extern "system" {
    fn OpenProcessToken(process: isize, access: u32, token: *mut isize) -> i32;
    fn OpenThreadToken(thread: isize, access: u32, as_self: i32, token: *mut isize) -> i32;
    fn GetTokenInformation(
        token: isize,
        class: i32,
        info: *mut core::ffi::c_void,
        len: u32,
        returned: *mut u32,
    ) -> i32;
}

#[link(name = "kernel32")]
extern "system" {
    fn GetCurrentProcess() -> isize;
    fn GetCurrentThread() -> isize;
    fn CloseHandle(h: isize) -> i32;
}

fn wide(s: &str) -> Vec<u16> {
    s.encode_utf16().chain(std::iter::once(0)).collect()
}

/// Set an installer property (immediate actions only).
fn set_property(h: MsiHandle, name: &str, value: &str) {
    let (n, v) = (wide(name), wide(value));
    // SAFETY: two valid NUL-terminated UTF-16 strings.
    unsafe { MsiSetPropertyW(h, n.as_ptr(), v.as_ptr()) };
}

/// Read an installer property; `None` when the call fails.
fn property(h: MsiHandle, prop: &str) -> Option<String> {
    let name = wide(prop);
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

/// Deferred custom action `WytSecureDataDir`: `%ProgramData%\WYT` gets "SYSTEM and Administrators
/// only, no inheritance". Fails the install (and rolls back) rather than leave the folder open.
#[no_mangle]
pub extern "system" fn WytSecureDataDir(h: MsiHandle) -> u32 {
    guarded(h, || {
        match wyt_service::win_store::restrict_dir_to_admins(&data_dir()) {
            Ok(()) => {
                info(
                    h,
                    "Wasted Youth Tracker: the data folder is restricted to SYSTEM and Administrators",
                );
                ERROR_SUCCESS
            }
            Err(e) => fail(h, &format!("Could not protect the data folder: {e}")),
        }
    })
}

/// Is the caller an elevated administrator (or SYSTEM)? Immediate actions run in the user's own
/// context, not as LocalSystem, so the data folder and the device key are only reachable with an
/// elevated token. The thread token is checked first (an action that impersonates the user),
/// then the process token. `Privileged` in the launch conditions is not enough on its own: it
/// is also true for installs that a policy elevates for a standard user.
fn is_elevated() -> bool {
    // SAFETY: handles from the current thread/process, closed below; `TokenElevation` writes a
    // 4-byte `TOKEN_ELEVATION` into the buffer whose size is passed.
    unsafe {
        let mut token: isize = 0;
        if OpenThreadToken(GetCurrentThread(), TOKEN_QUERY, 1, &mut token) == 0
            && OpenProcessToken(GetCurrentProcess(), TOKEN_QUERY, &mut token) == 0
        {
            return false;
        }
        let mut elevation: u32 = 0;
        let mut returned: u32 = 0;
        let ok = GetTokenInformation(
            token,
            TOKEN_ELEVATION_CLASS,
            (&mut elevation as *mut u32).cast(),
            std::mem::size_of::<u32>() as u32,
            &mut returned,
        );
        CloseHandle(token);
        ok != 0 && elevation != 0
    }
}

/// Immediate custom action `WytEnroll`, scheduled right after `InstallInitialize`. Reads the
/// `SERVER` and `ENROLL_TOKEN` properties itself (a hidden property is masked in the log but
/// readable here). On a new enrollment it sets `WYT_ENROLLED_NOW`, which schedules the rollback
/// action `WytUndoEnroll`. A refusal returns 1603 before anything is installed.
#[no_mangle]
pub extern "system" fn WytEnroll(h: MsiHandle) -> u32 {
    guarded(h, || {
        if !is_elevated() {
            return fail(h, &friendly::not_elevated(false));
        }
        let server = property(h, "SERVER").unwrap_or_default();
        let token = property(h, "ENROLL_TOKEN").unwrap_or_default();
        let result = enroll_action(&server, &token, &data_dir(), |dir, server, token| {
            app::run_enroll(dir, server, token)
        });
        drop(token);
        match result {
            Ok(Enrolled::New(id)) => {
                set_property(h, "WYT_ENROLLED_NOW", "1");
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
            // `e` is already plain language (friendly::explain_enroll_error).
            Err(e) => fail(h, &e),
        }
    })
}

/// Deferred rollback action `WytUndoEnroll` (no data, LocalSystem): the install failed after
/// `WytEnroll` had enrolled this PC, so the key and `service.toml` are removed again.
#[no_mangle]
pub extern "system" fn WytUndoEnroll(h: MsiHandle) -> u32 {
    guarded(h, || match undo_enrollment(&data_dir()) {
        Ok(()) => {
            info(
                h,
                "Wasted Youth Tracker: install rolled back; the device key and settings were removed",
            );
            ERROR_SUCCESS
        }
        // Never make a rollback fail: report and carry on.
        Err(e) => {
            info(h, &format!("Wasted Youth Tracker: rollback: {e}"));
            ERROR_SUCCESS
        }
    })
}

/// Immediate custom action `WytAuthorizeUninstall`, scheduled right after `InstallInitialize` of
/// a real removal. Reads `UNINSTALL_CODE` itself. A refusal (wrong, expired, used code, server
/// unreachable) returns 1603 before any file or service is touched: the removal fails closed.
#[no_mangle]
pub extern "system" fn WytAuthorizeUninstall(h: MsiHandle) -> u32 {
    guarded(h, || {
        if !is_elevated() {
            return fail(h, &friendly::not_elevated(true));
        }
        let code = property(h, "UNINSTALL_CODE").unwrap_or_default();
        let result = uninstall_action(&code, &data_dir(), app::run_authorize_uninstall);
        drop(code);
        match result {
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
            // `e` is already plain language (friendly::explain_uninstall_error).
            Err(e) => fail(h, &e),
        }
    })
}

/// Immediate action `WytCheckInput`, run by the install wizard when the parent presses Next on
/// the server/token page. Sets `WYT_INPUT_ERROR` to a plain-language problem, or to `""` when
/// the input is acceptable (the page then moves on), and stores the normalized `SERVER`. It
/// never fails the install itself and never sends the token anywhere.
#[no_mangle]
pub extern "system" fn WytCheckInput(h: MsiHandle) -> u32 {
    guarded(h, || {
        let server = property(h, "SERVER").unwrap_or_default();
        let token = property(h, "ENROLL_TOKEN").unwrap_or_default();
        let result = friendly::check_install_input(&server, &token, |s| {
            let (origin, _) = wyt_service::config::split_url(s).unwrap_or_default();
            UreqTransport::with_timeouts(&origin, Duration::from_secs(5), Duration::from_secs(10))
        });
        drop(token);
        match result {
            Ok(normalized) => {
                set_property(h, "SERVER", &normalized);
                set_property(h, "WYT_INPUT_ERROR", "");
            }
            Err(text) => set_property(h, "WYT_INPUT_ERROR", &text),
        }
        ERROR_SUCCESS
    })
}

/// Immediate action `WytCheckCode`, run by the uninstall page: checks only the shape of
/// `UNINSTALL_CODE` (only the server can say whether it is right, and that check uses the code
/// up) and sets `WYT_INPUT_ERROR` like [`WytCheckInput`].
#[no_mangle]
pub extern "system" fn WytCheckCode(h: MsiHandle) -> u32 {
    guarded(h, || {
        let code = property(h, "UNINSTALL_CODE").unwrap_or_default();
        let text = friendly::validate_uninstall_code(&code)
            .err()
            .unwrap_or_default();
        set_property(h, "WYT_INPUT_ERROR", &text);
        prepare_finish(h);
        ERROR_SUCCESS
    })
}

/// Fill the optional text and checkbox of the stock `ExitDialog` (the last page).
fn prepare_finish(h: MsiHandle) {
    let removing = property(h, "REMOVE").is_some_and(|r| r == "ALL");
    let server = property(h, "SERVER").unwrap_or_default();
    set_property(
        h,
        "WIXUI_EXITDIALOGOPTIONALTEXT",
        &friendly::finish_text(removing, &server),
    );
    let link = !removing && !server.trim().is_empty();
    let label = if link {
        "Open the dashboard in my web browser"
    } else {
        ""
    };
    set_property(h, "WIXUI_EXITDIALOGOPTIONALCHECKBOXTEXT", label);
    set_property(
        h,
        "WIXUI_EXITDIALOGOPTIONALCHECKBOX",
        if link { "1" } else { "" },
    );
}

/// Immediate action `WytPrepareFinish`, run when the parent presses Install on the last
/// confirmation page: prepares the final page (what to do next, link to the dashboard).
#[no_mangle]
pub extern "system" fn WytPrepareFinish(h: MsiHandle) -> u32 {
    guarded(h, || {
        prepare_finish(h);
        ERROR_SUCCESS
    })
}
