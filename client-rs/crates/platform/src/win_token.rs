//! Access tokens: who is a process, a thread or a named-pipe client, according to Windows.
//! This is the root of the helper identity rule (P3-8.3): the service only believes what these
//! functions return, never what a helper writes into a message.
//!
//! Needs a real PC to verify (`MANUAL-CHECKS.md`, HI-*).

use windows::core::{PCWSTR, PWSTR};
use windows::Win32::Foundation::{CloseHandle, LocalFree, HANDLE, HLOCAL, TRUE};
use windows::Win32::Security::Authorization::ConvertSidToStringSidW;
use windows::Win32::Security::{
    GetTokenInformation, LookupAccountSidW, RevertToSelf, TokenSessionId, TokenUser, PSID,
    SID_NAME_USE, TOKEN_QUERY, TOKEN_USER,
};
use windows::Win32::System::Pipes::ImpersonateNamedPipeClient;
use windows::Win32::System::Threading::{
    GetCurrentProcess, GetCurrentThread, OpenProcessToken, OpenThreadToken,
};

/// The user of a token.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct TokenAccount {
    /// `S-1-5-21-...`
    pub sid: String,
    /// Account name without the domain (what `WTSUserName` gives).
    pub name: String,
}

/// An open token handle, closed on drop.
#[derive(Debug)]
pub struct Token(HANDLE);

impl Drop for Token {
    fn drop(&mut self) {
        // SAFETY: the handle was opened by us and is closed exactly once here.
        unsafe {
            let _ = CloseHandle(self.0);
        }
    }
}

impl Token {
    /// Adopt a handle returned by an API such as `WTSQueryUserToken`. The caller must not close
    /// it; `Token` does.
    pub fn from_owned_handle(handle: HANDLE) -> Self {
        Self(handle)
    }

    /// The token of this process.
    pub fn current_process() -> Option<Self> {
        let mut raw = HANDLE::default();
        // SAFETY: the pseudo handle of the current process is always valid; `raw` receives a
        // token handle that `Token` closes.
        unsafe { OpenProcessToken(GetCurrentProcess(), TOKEN_QUERY, &mut raw) }.ok()?;
        Some(Self(raw))
    }

    /// The impersonation token of the calling thread (`None` if it does not impersonate).
    fn current_thread() -> Option<Self> {
        let mut raw = HANDLE::default();
        // SAFETY: the pseudo handle of the current thread is always valid; `raw` receives a
        // token handle that `Token` closes. OpenAsSelf is TRUE so the access check uses the
        // process identity, not the impersonated one.
        unsafe { OpenThreadToken(GetCurrentThread(), TOKEN_QUERY, TRUE, &mut raw) }.ok()?;
        Some(Self(raw))
    }

    /// The token of the client at the other end of a server-side named pipe handle. The thread
    /// impersonates the client only for the duration of this call. The client must have sent at
    /// least one message (a Windows requirement).
    pub fn of_pipe_client(pipe: HANDLE) -> Option<Self> {
        // SAFETY: `pipe` is a valid server-side pipe handle owned by the caller.
        unsafe { ImpersonateNamedPipeClient(pipe) }.ok()?;
        let token = Self::current_thread();
        // SAFETY: no arguments; undoes the impersonation above on this thread.
        let reverted = unsafe { RevertToSelf() }.is_ok();
        if !reverted {
            // Staying impersonated would be dangerous; refuse to continue with this thread's
            // identity in an unknown state.
            log_revert_failure();
            return None;
        }
        token
    }

    fn info(&self, class: windows::Win32::Security::TOKEN_INFORMATION_CLASS) -> Option<Vec<u64>> {
        let mut needed = 0u32;
        // SAFETY: a null buffer with length 0 only asks for the required size; failure with
        // ERROR_INSUFFICIENT_BUFFER is expected and ignored.
        let _ = unsafe { GetTokenInformation(self.0, class, None, 0, &mut needed) };
        if needed == 0 {
            return None;
        }
        // u64 elements give the 8-byte alignment the token structures require.
        let mut buf = vec![0u64; (needed as usize).div_ceil(8)];
        // SAFETY: `buf` is at least `needed` bytes and writable for the call.
        unsafe {
            GetTokenInformation(
                self.0,
                class,
                Some(buf.as_mut_ptr().cast()),
                needed,
                &mut needed,
            )
        }
        .ok()?;
        Some(buf)
    }

    /// The terminal-services session this token belongs to.
    pub fn session_id(&self) -> Option<u32> {
        // TokenSessionId is a single u32.
        self.info(TokenSessionId).map(|buf| buf[0] as u32)
    }

    /// SID and name of the token's user.
    pub fn account(&self) -> Option<TokenAccount> {
        let buf = self.info(TokenUser)?;
        // SAFETY: the call above filled `buf` with a TOKEN_USER (aligned, see `info`); the SID it
        // points to lives inside `buf`, which outlives this function body.
        let sid = unsafe { (*buf.as_ptr().cast::<TOKEN_USER>()).User.Sid };
        Some(TokenAccount {
            sid: sid_string(sid)?,
            name: account_name(sid)?,
        })
    }
}

fn log_revert_failure() {
    eprintln!("RevertToSelf failed after impersonating a pipe client");
}

/// `S-1-5-...` text of a SID.
fn sid_string(sid: PSID) -> Option<String> {
    let mut text = PWSTR::null();
    // SAFETY: `sid` is a valid SID (callers pass one that lives in a live buffer); `text`
    // receives a LocalAlloc string freed below.
    unsafe { ConvertSidToStringSidW(sid, &mut text) }.ok()?;
    // SAFETY: `text` is a valid NUL-terminated UTF-16 string until it is freed.
    let out = unsafe { text.to_string() }.ok();
    // SAFETY: `text` was allocated by ConvertSidToStringSidW with LocalAlloc.
    unsafe {
        let _ = LocalFree(HLOCAL(text.0.cast()));
    }
    out
}

/// Account name (no domain) for a SID, looked up on the local machine.
fn account_name(sid: PSID) -> Option<String> {
    let mut name = [0u16; 256];
    let mut domain = [0u16; 256];
    let mut name_len = name.len() as u32;
    let mut domain_len = domain.len() as u32;
    let mut kind = SID_NAME_USE::default();
    // SAFETY: both buffers are writable and their lengths (in characters) are passed in the
    // length arguments; `sid` is valid (see `sid_string`).
    unsafe {
        LookupAccountSidW(
            PCWSTR::null(),
            sid,
            PWSTR(name.as_mut_ptr()),
            &mut name_len,
            PWSTR(domain.as_mut_ptr()),
            &mut domain_len,
            &mut kind,
        )
    }
    .ok()?;
    String::from_utf16(&name[..name_len as usize])
        .ok()
        .filter(|n| !n.is_empty())
}

/// Session id of the calling process, from its own token.
pub fn current_session_id() -> Option<u32> {
    Token::current_process()?.session_id()
}
