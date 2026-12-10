//! Real Win32 implementations (windows-rs). Every `unsafe` block is wrapped in a small safe
//! function with a `// SAFETY:` comment.

use std::path::Path;
use std::time::Duration;

use windows::core::PWSTR;
use windows::Win32::Foundation::{CloseHandle, BOOL, FALSE, HANDLE, HWND, LPARAM, TRUE, WPARAM};
use windows::Win32::System::Diagnostics::ToolHelp::{
    CreateToolhelp32Snapshot, Process32FirstW, Process32NextW, PROCESSENTRY32W, TH32CS_SNAPPROCESS,
};
use windows::Win32::System::RemoteDesktop::ProcessIdToSessionId;
use windows::Win32::System::SystemInformation::GetTickCount;
use windows::Win32::System::Threading::{
    GetCurrentProcessId, OpenProcess, QueryFullProcessImageNameW, TerminateProcess,
    PROCESS_ACCESS_RIGHTS, PROCESS_NAME_WIN32, PROCESS_QUERY_LIMITED_INFORMATION,
    PROCESS_TERMINATE,
};
use windows::Win32::UI::Input::KeyboardAndMouse::{GetLastInputInfo, LASTINPUTINFO};
use windows::Win32::UI::WindowsAndMessaging::{
    EnumChildWindows, EnumWindows, GetAncestor, GetForegroundWindow, GetWindow, GetWindowLongW,
    GetWindowTextLengthW, GetWindowTextW, GetWindowThreadProcessId, IsWindow, IsWindowVisible,
    PostMessageW, GA_ROOTOWNER, GWL_EXSTYLE, GW_OWNER, WM_CLOSE, WS_EX_TOOLWINDOW,
};
use wyt_core::{RawWindow, WindowLookup};

use crate::control::{
    guard, is_frame_host, is_protected_process, CloseOutcome, ProcessKiller, WindowCloser,
};
use crate::error::{ErrorKind, PlatformError, Result};
use crate::input::{idle_from_ticks, ForegroundSource, ForegroundWindow, IdleSource};
use crate::watch::{ProcessInfo, ProcessLister};
use crate::windows_enum::{should_enumerate, HiddenPolicy, WindowEnumerator, WindowFlags};

pub(crate) fn hwnd_from_id(id: u64) -> HWND {
    HWND(id as usize as *mut core::ffi::c_void)
}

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

fn open_process(access: PROCESS_ACCESS_RIGHTS, pid: u32) -> windows::core::Result<OwnedHandle> {
    // SAFETY: OpenProcess has no memory preconditions; failure is an `Err`.
    unsafe { OpenProcess(access, false, pid) }.map(OwnedHandle)
}

/// Base image name (`notepad.exe`) of a process, or `None` if it cannot be opened.
pub(crate) fn process_image_name(pid: u32) -> Option<String> {
    image_name_of(&open_process(PROCESS_QUERY_LIMITED_INFORMATION, pid).ok()?)
}

/// Full path of a process's image, or `None` if it cannot be opened.
fn process_image_path(pid: u32) -> Option<String> {
    image_path_of(&open_process(PROCESS_QUERY_LIMITED_INFORMATION, pid).ok()?)
}

fn image_name_of(handle: &OwnedHandle) -> Option<String> {
    base_name(&image_path_of(handle)?)
}

fn base_name(path: &str) -> Option<String> {
    Path::new(path)
        .file_name()
        .map(|n| n.to_string_lossy().into_owned())
}

fn image_path_of(handle: &OwnedHandle) -> Option<String> {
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
    Some(String::from_utf16_lossy(&buf[..len as usize]))
}

impl WindowLookup for Win32Windows {
    fn title(&self, id: u64) -> Option<String> {
        let hwnd = hwnd_from_id(id);
        // SAFETY: plain query on a handle value.
        if unsafe { IsWindow(hwnd) }.as_bool() {
            Some(window_title(hwnd))
        } else {
            None
        }
    }
}

/// `WM_CLOSE` and process termination.
#[derive(Debug, Clone, Copy, Default)]
pub struct Win32Control;

impl WindowCloser for Win32Control {
    fn close(&self, id: u64, expected_title: &str) -> Result<CloseOutcome> {
        let hwnd = hwnd_from_id(id);
        // SAFETY: plain query on a handle value.
        let current = unsafe { IsWindow(hwnd) }
            .as_bool()
            .then(|| window_title(hwnd));
        if let Some(outcome) = guard(expected_title, current.as_deref()) {
            return Ok(outcome);
        }
        // SAFETY: PostMessageW with a parameterless WM_CLOSE passes no pointers.
        match unsafe { PostMessageW(hwnd, WM_CLOSE, WPARAM(0), LPARAM(0)) } {
            Ok(()) => Ok(CloseOutcome::Posted),
            Err(e) => Err(os_error("PostMessageW(WM_CLOSE)", &e)),
        }
    }
}

struct ChildPids {
    host: u32,
    found: Option<u32>,
}

unsafe extern "system" fn collect_child_pid(hwnd: HWND, lparam: LPARAM) -> BOOL {
    // SAFETY: `lparam` is the `&mut ChildPids` passed by `hosted_app_pid`, alive for the call.
    let state = unsafe { &mut *(lparam.0 as *mut ChildPids) };
    let pid = window_pid(hwnd);
    if pid != 0 && pid != state.host {
        state.found = Some(pid);
        return FALSE;
    }
    TRUE
}

/// For a window of the UWP frame host, the PID of the app living in a child window.
fn hosted_app_pid(hwnd: HWND, host_pid: u32) -> Option<u32> {
    let mut state = ChildPids {
        host: host_pid,
        found: None,
    };
    // SAFETY: the callback only touches `state`, which outlives the synchronous call.
    // The return value only says whether enumeration was stopped early, which we use on purpose.
    let _ = unsafe {
        EnumChildWindows(
            hwnd,
            Some(collect_child_pid),
            LPARAM(&mut state as *mut ChildPids as isize),
        )
    };
    state.found
}

impl ProcessKiller for Win32Control {
    fn kill_pid(&self, pid: u32) -> Result<()> {
        // SAFETY: no preconditions.
        if pid == 0 || pid == 4 || pid == unsafe { GetCurrentProcessId() } {
            return Err(PlatformError::new(ErrorKind::Protected, "kill_pid"));
        }
        let access = PROCESS_TERMINATE | PROCESS_QUERY_LIMITED_INFORMATION;
        let handle = open_process(access, pid).map_err(|e| os_error("OpenProcess", &e))?;
        // Name and terminate through the same handle so a recycled PID cannot be hit.
        match image_name_of(&handle) {
            Some(name) if is_protected_process(&name) => {
                return Err(PlatformError::new(ErrorKind::Protected, name));
            }
            Some(_) => {}
            None => return Err(PlatformError::new(ErrorKind::AccessDenied, "image name")),
        }
        // SAFETY: `handle` is a valid process handle with PROCESS_TERMINATE.
        unsafe { TerminateProcess(handle.0, 1) }.map_err(|e| os_error("TerminateProcess", &e))
    }

    fn kill_window_owner(&self, id: u64) -> Result<()> {
        let hwnd = hwnd_from_id(id);
        let mut pid = window_pid(hwnd);
        if pid == 0 {
            return Err(PlatformError::new(
                ErrorKind::NotFound,
                "window has no process",
            ));
        }
        if process_image_name(pid).is_some_and(|n| is_frame_host(&n)) {
            pid = hosted_app_pid(hwnd, pid)
                .ok_or_else(|| PlatformError::new(ErrorKind::Protected, "frame host"))?;
        }
        self.kill_pid(pid)
    }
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

/// Terminal-services session of a process, `None` if unknown.
fn session_of_pid(pid: u32) -> Option<u32> {
    let mut session = 0u32;
    // SAFETY: `session` outlives the call; failure is an `Err`.
    unsafe { ProcessIdToSessionId(pid, &mut session) }.ok()?;
    Some(session)
}

impl WindowEnumerator for Win32Windows {
    fn windows(&self) -> Result<Vec<RawWindow>> {
        self.windows_in_sessions(&[])
    }

    fn windows_in_sessions(&self, sessions: &[u32]) -> Result<Vec<RawWindow>> {
        let mut out = Vec::new();
        for hwnd in top_level_windows()? {
            if !sessions.is_empty()
                && !session_of_pid(window_pid(hwnd)).is_some_and(|s| sessions.contains(&s))
            {
                continue;
            }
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
            let path = process_image_path(window_pid(hwnd));
            let process = path.as_deref().and_then(base_name).unwrap_or_default();
            out.push(RawWindow {
                id: id_from_hwnd(root),
                title: window_title(root),
                process,
                path,
            });
        }
        Ok(out)
    }
}

/// Process snapshot via ToolHelp.
#[derive(Debug, Clone, Copy, Default)]
pub struct Win32Processes;

impl ProcessLister for Win32Processes {
    fn processes(&self) -> Result<Vec<ProcessInfo>> {
        // SAFETY: no pointers are passed; failure is an `Err`.
        let snapshot = OwnedHandle(
            unsafe { CreateToolhelp32Snapshot(TH32CS_SNAPPROCESS, 0) }
                .map_err(|e| os_error("CreateToolhelp32Snapshot", &e))?,
        );
        let mut entry = PROCESSENTRY32W {
            dwSize: std::mem::size_of::<PROCESSENTRY32W>() as u32,
            ..Default::default()
        };
        let mut out = Vec::new();
        // SAFETY: `entry` is valid for writes with `dwSize` set, as the API requires.
        let mut more = unsafe { Process32FirstW(snapshot.0, &mut entry) }.is_ok();
        while more {
            let len = entry
                .szExeFile
                .iter()
                .position(|&c| c == 0)
                .unwrap_or(entry.szExeFile.len());
            out.push(ProcessInfo {
                pid: entry.th32ProcessID,
                name: String::from_utf16_lossy(&entry.szExeFile[..len]),
                session: session_of_pid(entry.th32ProcessID),
            });
            // SAFETY: same buffer and snapshot as above.
            more = unsafe { Process32NextW(snapshot.0, &mut entry) }.is_ok();
        }
        Ok(out)
    }
}
