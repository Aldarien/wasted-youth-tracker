//! Windows side of the helper launcher (P3-8.5): list the sessions, start the helper in a
//! session as that session's user, and keep the whole thing running on its own thread.
//! Needs a real PC to verify (`MANUAL-CHECKS.md`, HI-*). The decisions are in `sessions`.

use std::collections::HashMap;
use std::ffi::c_void;
use std::path::PathBuf;
use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::Arc;
use std::thread::JoinHandle;
use std::time::Duration;

use windows::core::{PCWSTR, PWSTR};
use windows::Win32::Foundation::{CloseHandle, HANDLE, WAIT_TIMEOUT};
use windows::Win32::System::Environment::{CreateEnvironmentBlock, DestroyEnvironmentBlock};
use windows::Win32::System::RemoteDesktop::{
    WTSActive, WTSConnected, WTSDisconnected, WTSEnumerateSessionsW, WTSFreeMemory,
    WTSGetActiveConsoleSessionId, WTSQueryUserToken, WTS_CONNECTSTATE_CLASS,
    WTS_CURRENT_SERVER_HANDLE, WTS_SESSION_INFOW,
};
use windows::Win32::System::Threading::{
    CreateProcessAsUserW, WaitForSingleObject, CREATE_NO_WINDOW, CREATE_UNICODE_ENVIRONMENT,
    PROCESS_INFORMATION, STARTUPINFOW,
};
use wyt_platform::win_token::Token;

use crate::sessions::{
    pick_active, HelperLauncher, SessionInfo, SessionLister, SessionState, SharedSession, Spawner,
};
use crate::win_account::session_user_name;

/// `WTSGetActiveConsoleSessionId` result when no session is attached to the console.
const NO_CONSOLE: u32 = 0xFFFF_FFFF;

fn state_of(class: WTS_CONNECTSTATE_CLASS) -> SessionState {
    if class == WTSActive {
        SessionState::Active
    } else if class == WTSConnected {
        SessionState::Connected
    } else if class == WTSDisconnected {
        SessionState::Disconnected
    } else {
        SessionState::Other
    }
}

/// `WTSEnumerateSessionsW`.
#[derive(Debug, Default, Clone, Copy)]
pub struct WtsSessions;

impl SessionLister for WtsSessions {
    fn sessions(&self) -> Result<Vec<SessionInfo>, String> {
        let mut info: *mut WTS_SESSION_INFOW = std::ptr::null_mut();
        let mut count = 0u32;
        // SAFETY: out-pointers are valid locals; on success `info` points at `count` entries
        // that are freed below with WTSFreeMemory.
        unsafe { WTSEnumerateSessionsW(WTS_CURRENT_SERVER_HANDLE, 0, 1, &mut info, &mut count) }
            .map_err(|e| e.to_string())?;
        // SAFETY: WTSEnumerateSessionsW returned `count` valid, initialised entries at `info`,
        // which stay alive until WTSFreeMemory below; the slice is copied out before that.
        let raw = unsafe { std::slice::from_raw_parts(info, count as usize) };
        let list = raw
            .iter()
            .map(|s| SessionInfo {
                id: s.SessionId,
                state: state_of(s.State),
                has_user: session_user_name(s.SessionId).is_some(),
            })
            .collect();
        // SAFETY: `info` was allocated by WTSEnumerateSessionsW and is not used afterwards.
        unsafe { WTSFreeMemory(info.cast::<c_void>()) };
        Ok(list)
    }
}

struct Child {
    process: HANDLE,
}

impl Drop for Child {
    fn drop(&mut self) {
        // SAFETY: the handle came from CreateProcessAsUserW and is closed exactly once here.
        // The helper process itself keeps running.
        unsafe {
            let _ = CloseHandle(self.process);
        }
    }
}

// SAFETY: a process handle is a kernel object reference with no thread affinity.
unsafe impl Send for Child {}

/// `WTSQueryUserToken` + `CreateProcessAsUser`.
#[derive(Debug)]
pub struct WinLauncher {
    helper_path: PathBuf,
    children: HashMap<u32, Child>,
}

impl std::fmt::Debug for Child {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.write_str("Child")
    }
}

impl WinLauncher {
    pub fn new(helper_path: PathBuf) -> Self {
        Self {
            helper_path,
            children: HashMap::new(),
        }
    }
}

fn wide(s: &str) -> Vec<u16> {
    s.encode_utf16().chain(Some(0)).collect()
}

impl HelperLauncher for WinLauncher {
    fn launch(&mut self, session: u32) -> Result<u32, String> {
        if !self.helper_path.is_absolute() {
            return Err(format!(
                "helper path {} is not absolute",
                self.helper_path.display()
            ));
        }
        let exe = self.helper_path.to_string_lossy().into_owned();
        let mut raw = HANDLE::default();
        // SAFETY: `raw` is a valid out-pointer; the token is closed by `Token`. Needs
        // SeTcbPrivilege, which LocalSystem has.
        unsafe { WTSQueryUserToken(session, &mut raw) }.map_err(|e| format!("token: {e}"))?;
        let token = Token::from_owned_handle(raw);

        let mut env: *mut c_void = std::ptr::null_mut();
        // SAFETY: `env` is a valid out-pointer and `raw` a live primary token; the block is
        // destroyed below.
        unsafe { CreateEnvironmentBlock(&mut env, raw, false) }
            .map_err(|e| format!("environment: {e}"))?;

        let exe_w = wide(&exe);
        // The command line is the quoted path; CreateProcessAsUserW may modify the buffer.
        let mut cmd = wide(&format!("\"{exe}\""));
        let mut desktop = wide("winsta0\\default");
        let startup = STARTUPINFOW {
            cb: std::mem::size_of::<STARTUPINFOW>() as u32,
            lpDesktop: PWSTR(desktop.as_mut_ptr()),
            ..Default::default()
        };
        let mut info = PROCESS_INFORMATION::default();
        // SAFETY: all pointers refer to live, NUL-terminated buffers owned by this function;
        // `env` is a Unicode environment block (CREATE_UNICODE_ENVIRONMENT); `raw` is a primary
        // token (WTSQueryUserToken returns one).
        let created = unsafe {
            CreateProcessAsUserW(
                raw,
                PCWSTR(exe_w.as_ptr()),
                PWSTR(cmd.as_mut_ptr()),
                None,
                None,
                false,
                CREATE_UNICODE_ENVIRONMENT | CREATE_NO_WINDOW,
                Some(env),
                PCWSTR::null(),
                &startup,
                &mut info,
            )
        };
        // SAFETY: `env` was created above and is not used after this call.
        unsafe {
            let _ = DestroyEnvironmentBlock(env);
        }
        drop(token);
        created.map_err(|e| format!("CreateProcessAsUser: {e}"))?;
        // SAFETY: the thread handle is ours and unused.
        unsafe {
            let _ = CloseHandle(info.hThread);
        }
        self.children.insert(
            session,
            Child {
                process: info.hProcess,
            },
        );
        Ok(info.dwProcessId)
    }

    fn is_running(&mut self, session: u32) -> bool {
        self.children.get(&session).is_some_and(|c| {
            // SAFETY: the handle is live (owned by `Child`); a zero timeout only polls.
            unsafe { WaitForSingleObject(c.process, 0) == WAIT_TIMEOUT }
        })
    }

    fn forget(&mut self, session: u32) {
        self.children.remove(&session);
    }
}

/// Runs the [`Spawner`] once a second on its own thread and publishes the active session.
#[derive(Debug)]
pub struct SpawnerThread {
    stop: Arc<AtomicBool>,
    thread: Option<JoinHandle<()>>,
}

impl SpawnerThread {
    pub fn start(helper_path: PathBuf, active: SharedSession) -> Self {
        let stop = Arc::new(AtomicBool::new(false));
        let flag = Arc::clone(&stop);
        let thread = std::thread::spawn(move || {
            let mut spawner = Spawner::new(WtsSessions, WinLauncher::new(helper_path));
            let start = std::time::Instant::now();
            while !flag.load(Ordering::Relaxed) {
                let now = i64::try_from(start.elapsed().as_secs()).unwrap_or(i64::MAX);
                for event in spawner.tick(now) {
                    log::info!("helper: {event:?}");
                }
                // SAFETY: no arguments, no pointers.
                let console = match unsafe { WTSGetActiveConsoleSessionId() } {
                    NO_CONSOLE => None,
                    id => Some(id),
                };
                active.set(pick_active(console, spawner.last_sessions()));
                active.set_sessions(spawner.last_sessions());
                std::thread::sleep(Duration::from_secs(1));
            }
        });
        Self {
            stop,
            thread: Some(thread),
        }
    }
}

impl Drop for SpawnerThread {
    fn drop(&mut self) {
        self.stop.store(true, Ordering::Relaxed);
        if let Some(t) = self.thread.take() {
            let _ = t.join();
        }
    }
}
