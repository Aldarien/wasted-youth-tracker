//! Real Win32 implementations (windows-rs). Every `unsafe` block is wrapped in a small safe
//! function with a `// SAFETY:` comment.

use std::path::Path;
use std::time::Duration;

use windows::core::PWSTR;
use windows::Win32::Foundation::{CloseHandle, BOOL, HANDLE, HWND, LPARAM, TRUE};
use windows::Win32::System::SystemInformation::GetTickCount;
use windows::Win32::System::Threading::{
    OpenProcess, QueryFullProcessImageNameW, PROCESS_NAME_WIN32, PROCESS_QUERY_LIMITED_INFORMATION,
};
use windows::Win32::UI::Input::KeyboardAndMouse::{GetLastInputInfo, LASTINPUTINFO};
use windows::Win32::UI::WindowsAndMessaging::{
    EnumWindows, GetAncestor, GetForegroundWindow, GetWindow, GetWindowLongW, GetWindowTextLengthW,
    GetWindowTextW, GetWindowThreadProcessId, IsWindowVisible, GA_ROOTOWNER, GWL_EXSTYLE, GW_OWNER,
    WS_EX_TOOLWINDOW,
};
use wyt_core::RawWindow;

use crate::error::{ErrorKind, PlatformError, Result};
use crate::input::{idle_from_ticks, ForegroundSource, ForegroundWindow, IdleSource};
use crate::windows_enum::{should_enumerate, HiddenPolicy, WindowEnumerator, WindowFlags};

pub(crate) fn id_from_hwnd(hwnd: HWND) -> u64 {
    hwnd.0 as usize as u64
}

pub(crate) fn os_error(context: &str, e: &windows::core::Error) -> PlatformError {
    // HRESULT_FROM_WIN32: 5 = access denied; 1400/87/6 = invalid window/parameter/handle.
    let code = e.code().0 as u32;
    let kind = match code {
        0x8007_0005 => ErrorKind::AccessDenied,
        0x8007_0578 | 0x8007_0057 | 0x8007_0006 => ErrorKind::NotFound,
        other => ErrorKind::Os(other),
    };
    PlatformError::new(kind, context)
}

pub(crate) fn window_title(hwnd: HWND) -> String {
    // SAFETY: plain query on a handle value; an invalid hwnd yields 0.
    let len = unsafe { GetWindowTextLengthW(hwnd) };
    if len <= 0 {
        return String::new();
    }
    let mut buf = vec![0u16; len as usize + 1];
    // SAFETY: `buf` is a valid writable slice for the duration of the call.
    let copied = unsafe { GetWindowTextW(hwnd, &mut buf) };
    String::from_utf16_lossy(&buf[..copied.max(0) as usize])
}

pub(crate) fn window_pid(hwnd: HWND) -> u32 {
    let mut pid = 0u32;
    // SAFETY: `pid` outlives the call; an invalid hwnd leaves it 0.
    unsafe { GetWindowThreadProcessId(hwnd, Some(&mut pid)) };
    pid
}

fn is_visible(hwnd: HWND) -> bool {
    // SAFETY: plain query on a handle value.
    unsafe { IsWindowVisible(hwnd) }.as_bool()
}

fn has_owner(hwnd: HWND) -> bool {
    // SAFETY: plain query; `Err` means "no owner".
    unsafe { GetWindow(hwnd, GW_OWNER) }.is_ok_and(|h| !h.0.is_null())
}

fn is_tool_window(hwnd: HWND) -> bool {
    // SAFETY: plain query on a handle value.
    let ex = unsafe { GetWindowLongW(hwnd, GWL_EXSTYLE) } as u32;
    ex & WS_EX_TOOLWINDOW.0 != 0
}

pub(crate) fn root_owner(hwnd: HWND) -> HWND {
    // SAFETY: plain query on a handle value.
    let root = unsafe { GetAncestor(hwnd, GA_ROOTOWNER) };
    if root.0.is_null() {
        hwnd
    } else {
        root
    }
}

/// Process handle closed on drop.
pub(crate) struct OwnedHandle(pub HANDLE);

impl Drop for OwnedHandle {
    fn drop(&mut self) {
        // SAFETY: the handle was returned by OpenProcess and is closed exactly once.
        let _ = unsafe { CloseHandle(self.0) };
    }
}

/// Base image name (`notepad.exe`) of a process, or `None` if it cannot be opened.
pub(crate) fn process_image_name(pid: u32) -> Option<String> {
    // SAFETY: OpenProcess has no memory preconditions; failure is an `Err`.
    let handle =
        OwnedHandle(unsafe { OpenProcess(PROCESS_QUERY_LIMITED_INFORMATION, false, pid) }.ok()?);
    let mut buf = vec![0u16; 1024];
    let mut len = buf.len() as u32;
    // SAFETY: `buf`/`len` are valid for the call and `len` is the buffer capacity.
    unsafe {
        QueryFullProcessImageNameW(
            handle.0,
            PROCESS_NAME_WIN32,
            PWSTR(buf.as_mut_ptr()),
            &mut len,
        )
    }
    .ok()?;
    let full = String::from_utf16_lossy(&buf[..len as usize]);
    Path::new(&full)
        .file_name()
        .map(|n| n.to_string_lossy().into_owned())
}

/// Foreground window via `GetForegroundWindow`, idle time via `GetLastInputInfo`.
#[derive(Debug, Clone, Copy, Default)]
pub struct Win32Input;

impl ForegroundSource for Win32Input {
    fn foreground(&self) -> Result<Option<ForegroundWindow>> {
        // SAFETY: no preconditions; returns a null handle when nothing has focus.
        let hwnd = unsafe { GetForegroundWindow() };
        if hwnd.0.is_null() {
            return Ok(None);
        }
        let root = root_owner(hwnd);
        let pid = window_pid(hwnd);
        Ok(Some(ForegroundWindow {
            id: id_from_hwnd(root),
            title: window_title(root),
            pid,
            process: process_image_name(pid).unwrap_or_default(),
        }))
    }
}

impl IdleSource for Win32Input {
    fn idle_for(&self) -> Result<Duration> {
        let mut info = LASTINPUTINFO {
            cbSize: std::mem::size_of::<LASTINPUTINFO>() as u32,
            dwTime: 0,
        };
        // SAFETY: `info` is valid for writes and `cbSize` is set as the API requires.
        if !unsafe { GetLastInputInfo(&mut info) }.as_bool() {
            return Err(PlatformError::new(ErrorKind::Os(0), "GetLastInputInfo"));
        }
        // SAFETY: no preconditions.
        let now = unsafe { GetTickCount() };
        Ok(idle_from_ticks(now, info.dwTime))
    }
}

/// `EnumWindows` based [`WindowEnumerator`].
#[derive(Debug, Clone, Copy, Default)]
pub struct Win32Windows {
    pub policy: HiddenPolicy,
}

struct EnumState {
    hwnds: Vec<HWND>,
}

unsafe extern "system" fn collect(hwnd: HWND, lparam: LPARAM) -> BOOL {
    // SAFETY: `lparam` is the `&mut EnumState` passed by `top_level_windows`, alive and
    // exclusively borrowed for the whole `EnumWindows` call.
    let state = unsafe { &mut *(lparam.0 as *mut EnumState) };
    state.hwnds.push(hwnd);
    TRUE
}

fn top_level_windows() -> Result<Vec<HWND>> {
    let mut state = EnumState { hwnds: Vec::new() };
    // SAFETY: the callback only touches `state`, which outlives the synchronous call.
    unsafe { EnumWindows(Some(collect), LPARAM(&mut state as *mut EnumState as isize)) }
        .map_err(|e| os_error("EnumWindows", &e))?;
    Ok(state.hwnds)
}

impl WindowEnumerator for Win32Windows {
    fn windows(&self) -> Result<Vec<RawWindow>> {
        let mut out = Vec::new();
        for hwnd in top_level_windows()? {
            let flags = WindowFlags {
                visible: is_visible(hwnd),
                owned: has_owner(hwnd),
                tool_window: is_tool_window(hwnd),
                has_title: !window_title(hwnd).is_empty(),
            };
            if !should_enumerate(flags, self.policy) {
                continue;
            }
            let root = root_owner(hwnd);
            // CB-024/CB-027: title of the root owner, process of the original window.
            let process = process_image_name(window_pid(hwnd)).unwrap_or_default();
            out.push(RawWindow {
                id: id_from_hwnd(root),
                title: window_title(root),
                process,
            });
        }
        Ok(out)
    }
}
