//! Which Windows account is being tracked (Windows only; needs a real PC to verify).
//!
//! Service mode: the console session's user, read from that session's token, never from
//! anything a process in the session claims (P3-8.3 keeps that rule). `--console` mode: the
//! account of the process itself.

use windows::core::PWSTR;
use windows::Win32::Foundation::{CloseHandle, LocalFree, HANDLE, HLOCAL};
use windows::Win32::Security::Authorization::ConvertSidToStringSidW;
use windows::Win32::Security::{GetTokenInformation, TokenUser, TOKEN_QUERY, TOKEN_USER};
use windows::Win32::System::RemoteDesktop::{
    WTSFreeMemory, WTSGetActiveConsoleSessionId, WTSQuerySessionInformationW, WTSQueryUserToken,
    WTSUserName, WTS_CURRENT_SERVER_HANDLE,
};
use windows::Win32::System::Threading::{GetCurrentProcess, OpenProcessToken};
use windows::Win32::System::Time::{GetTimeZoneInformation, TIME_ZONE_INFORMATION};
use wyt_core::protocol::AccountRef;

use crate::runner::{AccountSource, ActiveAccount};

/// `WTSGetActiveConsoleSessionId` result when no session is attached to the console.
const NO_SESSION: u32 = 0xFFFF_FFFF;

struct Token(HANDLE);

impl Drop for Token {
    fn drop(&mut self) {
        // SAFETY: the handle was opened by us and is closed exactly once here.
        unsafe {
            let _ = CloseHandle(self.0);
        }
    }
}

/// `S-1-5-21-...` of the token's user.
fn sid_string(token: &Token) -> Option<String> {
    let mut needed = 0u32;
    // SAFETY: a null buffer with length 0 only asks for the required size; failure with
    // ERROR_INSUFFICIENT_BUFFER is expected and ignored.
    let _ = unsafe { GetTokenInformation(token.0, TokenUser, None, 0, &mut needed) };
    if needed == 0 {
        return None;
    }
    // u64 elements give the 8-byte alignment TOKEN_USER requires.
    let mut buf = vec![0u64; (needed as usize).div_ceil(8)];
    // SAFETY: `buf` is at least `needed` bytes and writable for the call.
    unsafe {
        GetTokenInformation(
            token.0,
            TokenUser,
            Some(buf.as_mut_ptr().cast()),
            needed,
            &mut needed,
        )
    }
    .ok()?;
    // SAFETY: the call above filled `buf` with a TOKEN_USER (aligned, see above); the SID it
    // points to lives inside `buf`, which outlives this block.
    let sid = unsafe { (*buf.as_ptr().cast::<TOKEN_USER>()).User.Sid };
    let mut text = PWSTR::null();
    // SAFETY: `sid` is a valid SID (above); `text` receives a LocalAlloc string freed below.
    unsafe { ConvertSidToStringSidW(sid, &mut text) }.ok()?;
    // SAFETY: `text` is a valid NUL-terminated UTF-16 string until it is freed.
    let out = unsafe { text.to_string() }.ok();
    // SAFETY: `text` was allocated by ConvertSidToStringSidW with LocalAlloc.
    unsafe {
        let _ = LocalFree(HLOCAL(text.0.cast()));
    }
    out
}

/// The account that runs this process (`--console`).
#[derive(Debug, Clone, Copy, Default)]
pub struct ProcessTokenAccount;

impl AccountSource for ProcessTokenAccount {
    fn accounts(&self) -> Vec<ActiveAccount> {
        self.account().map(ActiveAccount::new).into_iter().collect()
    }
}

impl ProcessTokenAccount {
    fn account(&self) -> Option<AccountRef> {
        let mut raw = HANDLE::default();
        // SAFETY: the pseudo handle of the current process is always valid; `raw` receives a
        // token handle that `Token` closes.
        unsafe { OpenProcessToken(GetCurrentProcess(), TOKEN_QUERY, &mut raw) }.ok()?;
        let token = Token(raw);
        Some(AccountRef {
            sid: sid_string(&token)?,
            name: std::env::var("USERNAME").unwrap_or_default(),
        })
    }
}

/// The user logged on at the physical console (needs `SeTcbPrivilege`, which SYSTEM has).
#[derive(Debug, Clone, Copy, Default)]
pub struct ConsoleSessionAccount;

pub(crate) fn session_user_name(session: u32) -> Option<String> {
    let mut buffer = PWSTR::null();
    let mut bytes = 0u32;
    // SAFETY: out-pointers are valid locals; on success `buffer` holds a WTS allocation that is
    // freed below with WTSFreeMemory.
    unsafe {
        WTSQuerySessionInformationW(
            WTS_CURRENT_SERVER_HANDLE,
            session,
            WTSUserName,
            &mut buffer,
            &mut bytes,
        )
    }
    .ok()?;
    // SAFETY: WTSUserName yields a NUL-terminated UTF-16 string.
    let name = unsafe { buffer.to_string() }.ok();
    // SAFETY: allocated by WTSQuerySessionInformationW just above.
    unsafe { WTSFreeMemory(buffer.0.cast()) };
    name.filter(|n| !n.is_empty())
}

impl AccountSource for ConsoleSessionAccount {
    fn accounts(&self) -> Vec<ActiveAccount> {
        self.account().map(ActiveAccount::new).into_iter().collect()
    }
}

impl ConsoleSessionAccount {
    fn account(&self) -> Option<AccountRef> {
        // SAFETY: no arguments, no pointers.
        let session = unsafe { WTSGetActiveConsoleSessionId() };
        if session == NO_SESSION {
            return None;
        }
        let mut raw = HANDLE::default();
        // SAFETY: `raw` is a valid out-pointer; the handle is closed by `Token`.
        unsafe { WTSQueryUserToken(session, &mut raw) }.ok()?;
        let token = Token(raw);
        Some(AccountRef {
            sid: sid_string(&token)?,
            name: session_user_name(session)?,
        })
    }
}

/// Seconds the local time of this PC is ahead of UTC (negative to the west), daylight saving
/// included; it decides when the day of an unassigned account's default allowance ends.
pub fn local_utc_offset(_unix_time: i64) -> i64 {
    let mut tz = TIME_ZONE_INFORMATION::default();
    // SAFETY: `tz` is a valid out-pointer for the call.
    let id = unsafe { GetTimeZoneInformation(&mut tz) };
    // Windows reports the bias as minutes to add to local time to get UTC.
    let extra = match id {
        1 => tz.StandardBias,
        2 => tz.DaylightBias,
        _ => 0,
    };
    -i64::from(tz.Bias + extra) * 60
}
