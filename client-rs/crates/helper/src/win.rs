//! Thin Win32 adapters for the helper windows (P3-9). All the text and rules are in
//! [`crate::dialog`]; this file draws a [`DialogSpec`] and plays beeps. Not runnable in the
//! Docker checks: see `client-rs/crates/platform/MANUAL-CHECKS.md` (section P3-9).
//!
//! One UI thread owns every window and its message loop, so the pipe loop never blocks on a
//! window. Commands reach it over a channel plus a thread message that wakes `GetMessage`.

use std::collections::HashMap;
use std::ffi::c_void;
use std::sync::mpsc::{channel, Receiver, Sender};
use std::thread;

use windows::core::{w, PCWSTR};
use windows::Win32::Foundation::{HINSTANCE, HWND, LPARAM, LRESULT, RECT, WPARAM};
use windows::Win32::Graphics::Gdi::{GetStockObject, ANSI_FIXED_FONT, DEFAULT_GUI_FONT, HBRUSH};
use windows::Win32::System::Diagnostics::Debug::Beep;
use windows::Win32::System::LibraryLoader::GetModuleHandleW;
use windows::Win32::System::Threading::GetCurrentThreadId;
use windows::Win32::UI::WindowsAndMessaging::*;

use crate::dialog::{beeps, DialogKind, DialogSpec, Placement, Sound, Sounder, Surface};
use crate::{Observer, Snapshot};
use wyt_ipc::WindowInfo;
use wyt_platform::win::{Win32Input, Win32Windows};
use wyt_platform::{ForegroundSource, WindowEnumerator};

const CLASS: PCWSTR = w!("WytHelperDialog");
/// Estimated cell of `ANSI_FIXED_FONT`; the controls are sized from it.
const CHAR_W: i32 = 8;
const CHAR_H: i32 = 16;
const MARGIN: i32 = 12;

/// Id of the "ask for more time" button.
const ASK_ID: i32 = 1001;

/// What the button does (set once by the helper: opens its own short connection to the service).
static REQUEST_HOOK: std::sync::OnceLock<Box<dyn Fn() + Send + Sync>> = std::sync::OnceLock::new();

/// Registers the function run when the child presses "ask for more time".
pub fn set_request_hook(hook: Box<dyn Fn() + Send + Sync>) {
    let _ = REQUEST_HOOK.set(hook);
}

enum Cmd {
    Show(Box<DialogSpec>, Sender<Result<(), String>>),
    Destroy(DialogKind),
}

/// [`Surface`] backed by a UI thread.
#[derive(Debug)]
pub struct Win32Surface {
    tx: Sender<Cmd>,
    thread_id: u32,
}

impl Win32Surface {
    pub fn start() -> Result<Self, String> {
        let (tx, rx) = channel();
        let (ready_tx, ready_rx) = channel();
        thread::Builder::new()
            .name("wyt-ui".into())
            .spawn(move || ui_thread(&rx, &ready_tx))
            .map_err(|e| e.to_string())?;
        let thread_id = ready_rx.recv().map_err(|_| "UI thread died".to_owned())??;
        Ok(Self { tx, thread_id })
    }

    fn wake(&self) {
        // SAFETY: plain FFI call with a thread id owned by our own UI thread.
        unsafe {
            let _ = PostThreadMessageW(self.thread_id, WM_APP, WPARAM(0), LPARAM(0));
        }
    }
}

impl Surface for Win32Surface {
    fn show(&mut self, spec: &DialogSpec) -> Result<(), String> {
        let (reply_tx, reply_rx) = channel();
        self.tx
            .send(Cmd::Show(Box::new(spec.clone()), reply_tx))
            .map_err(|_| "UI thread ended".to_owned())?;
        self.wake();
        reply_rx.recv().map_err(|_| "UI thread ended".to_owned())?
    }

    fn destroy(&mut self, kind: DialogKind) {
        if self.tx.send(Cmd::Destroy(kind)).is_ok() {
            self.wake();
        }
    }

    fn notify(&mut self, title: &str, text: &str) -> Result<(), String> {
        crate::toast::show(title, text)
    }
}

fn ui_thread(rx: &Receiver<Cmd>, ready: &Sender<Result<u32, String>>) {
    // SAFETY: all calls below run on this thread, which owns every window it creates.
    unsafe {
        let mut msg = MSG::default();
        // Force the thread's message queue into existence before anyone posts to it.
        let _ = PeekMessageW(&mut msg, None, WM_USER, WM_USER, PM_NOREMOVE);
        if let Err(e) = register_class() {
            let _ = ready.send(Err(e));
            return;
        }
        let _ = ready.send(Ok(GetCurrentThreadId()));

        let mut windows: HashMap<DialogKind, HWND> = HashMap::new();
        while GetMessageW(&mut msg, None, 0, 0).0 > 0 {
            if msg.hwnd.0.is_null() && msg.message == WM_APP {
                while let Ok(cmd) = rx.try_recv() {
                    match cmd {
                        Cmd::Show(spec, reply) => {
                            let r = show(&mut windows, &spec);
                            let _ = reply.send(r);
                        }
                        Cmd::Destroy(kind) => close(&mut windows, kind),
                    }
                }
                continue;
            }
            // Enter/Escape/Tab in our windows: IsDialogMessage turns them into OK/Cancel.
            let root = GetAncestor(msg.hwnd, GA_ROOT);
            if windows.values().any(|w| *w == root) && IsDialogMessageW(root, &msg).as_bool() {
                continue;
            }
            let _ = TranslateMessage(&msg);
            DispatchMessageW(&msg);
        }
    }
}

unsafe fn register_class() -> Result<(), String> {
    // SAFETY: standard class registration; the class name and window procedure outlive the process.
    unsafe {
        let module = GetModuleHandleW(None).map_err(|e| e.to_string())?;
        let class = WNDCLASSW {
            lpfnWndProc: Some(wnd_proc),
            hInstance: HINSTANCE(module.0),
            lpszClassName: CLASS,
            hCursor: LoadCursorW(None, IDC_ARROW).unwrap_or_default(),
            // The logo, resource id 1 of this executable (build.rs); none without it, the system default then.
            hIcon: LoadIconW(HINSTANCE(module.0), PCWSTR(1 as *const u16)).unwrap_or_default(),
            // COLOR_WINDOW + 1 is the documented way to ask for the system window colour.
            hbrBackground: HBRUSH((5 + 1) as usize as *mut c_void),
            ..Default::default()
        };
        if RegisterClassW(&class) == 0 {
            return Err("RegisterClassW failed".into());
        }
    }
    Ok(())
}

unsafe extern "system" fn wnd_proc(hwnd: HWND, msg: u32, wp: WPARAM, lp: LPARAM) -> LRESULT {
    // SAFETY: called by the system on the UI thread with a valid window.
    unsafe {
        match msg {
            // OK button, Enter (IDOK) and Escape (IDCANCEL) destroy the window (CB-146).
            WM_COMMAND => {
                let id = (wp.0 & 0xffff) as i32;
                if id == IDOK.0 || id == IDCANCEL.0 {
                    let _ = DestroyWindow(hwnd);
                } else if id == ASK_ID {
                    // Hide the button: one ask per message (the server limits repeats too).
                    if let Ok(button) = GetDlgItem(hwnd, ASK_ID) {
                        let _ = ShowWindow(button, SW_HIDE);
                    }
                    if let Some(hook) = REQUEST_HOOK.get() {
                        hook();
                    }
                }
                LRESULT(0)
            }
            WM_CLOSE => {
                let _ = DestroyWindow(hwnd);
                LRESULT(0)
            }
            _ => DefWindowProcW(hwnd, msg, wp, lp),
        }
    }
}

fn wide(s: &str) -> Vec<u16> {
    s.encode_utf16().chain(Some(0)).collect()
}

fn close(windows: &mut HashMap<DialogKind, HWND>, kind: DialogKind) {
    if let Some(h) = windows.remove(&kind) {
        // SAFETY: `h` was created on this thread; IsWindow guards a window the user closed.
        unsafe {
            if IsWindow(h).as_bool() {
                let _ = DestroyWindow(h);
            }
        }
    }
}

fn show(windows: &mut HashMap<DialogKind, HWND>, spec: &DialogSpec) -> Result<(), String> {
    close(windows, spec.kind);
    // SAFETY: runs on the UI thread; every handle comes from the calls just before it.
    unsafe {
        let longest = spec
            .body
            .lines()
            .chain(spec.message.as_deref())
            .map(|l| l.chars().count())
            .max()
            .unwrap_or(0);
        let min_w = if spec.wide { 700 } else { 320 };
        let body_w =
            (i32::try_from(longest).unwrap_or(i32::MAX / 16) * CHAR_W + 24).clamp(min_w, 1400);
        let body_h = i32::try_from(spec.visible_lines.max(1)).unwrap_or(20) * CHAR_H + 8;
        let message_h = if spec.message.is_some() { 28 } else { 0 };
        let button_h = 28;
        let client_w = body_w + 2 * MARGIN;
        let client_h = MARGIN
            + message_h
            + if spec.body.is_empty() { 0 } else { body_h + 8 }
            + button_h
            + MARGIN;

        let style = WS_OVERLAPPED | WS_CAPTION | WS_SYSMENU;
        let ex = if spec.always_on_top {
            WS_EX_TOPMOST
        } else {
            WINDOW_EX_STYLE(0)
        };
        let mut rect = RECT {
            left: 0,
            top: 0,
            right: client_w,
            bottom: client_h,
        };
        let _ = AdjustWindowRectEx(&mut rect, style, false, ex);
        let (w, h) = (rect.right - rect.left, rect.bottom - rect.top);
        let (x, y) = match spec.placement {
            Placement::TopLeft => (42, 42),
            Placement::TopCenter => ((GetSystemMetrics(SM_CXSCREEN) - w) / 2, 42),
            Placement::Default => (CW_USEDEFAULT, CW_USEDEFAULT),
        };

        let module = GetModuleHandleW(None).map_err(|e| e.to_string())?;
        let instance = HINSTANCE(module.0);
        let title = wide(&spec.title);
        let hwnd = CreateWindowExW(
            ex,
            CLASS,
            PCWSTR(title.as_ptr()),
            style,
            x,
            y,
            w,
            h,
            None,
            None,
            instance,
            None,
        )
        .map_err(|e| e.to_string())?;

        let gui_font = GetStockObject(DEFAULT_GUI_FONT);
        let fixed_font = GetStockObject(ANSI_FIXED_FONT);
        let set_font = |child: HWND, font: windows::Win32::Graphics::Gdi::HGDIOBJ| {
            SendMessageW(child, WM_SETFONT, WPARAM(font.0 as usize), LPARAM(1));
        };
        let child = |class: PCWSTR, text: &str, style: WINDOW_STYLE, x, y, w, h, id: usize| {
            let t = wide(text);
            CreateWindowExW(
                WINDOW_EX_STYLE(0),
                class,
                PCWSTR(t.as_ptr()),
                WS_CHILD | WS_VISIBLE | style,
                x,
                y,
                w,
                h,
                hwnd,
                HMENU(id as *mut c_void),
                instance,
                None,
            )
        };

        let mut top = MARGIN;
        if let Some(m) = &spec.message {
            if let Ok(c) = child(w!("STATIC"), m, WINDOW_STYLE(0), MARGIN, top, body_w, 20, 0) {
                set_font(c, gui_font);
            }
            top += message_h;
        }
        if !spec.body.is_empty() {
            let es = WS_BORDER
                | WS_VSCROLL
                | WINDOW_STYLE((ES_MULTILINE | ES_READONLY | ES_AUTOVSCROLL) as u32);
            if let Ok(c) = child(w!("EDIT"), &spec.body, es, MARGIN, top, body_w, body_h, 0) {
                set_font(c, fixed_font);
            }
            top += body_h + 8;
        }
        let mut ok_x = (client_w - 80) / 2;
        if let Some(label) = &spec.extra_button {
            let ask_w = 190;
            let ask_x = (client_w - (ask_w + 8 + 80)) / 2;
            ok_x = ask_x + ask_w + 8;
            if let Ok(c) = child(
                w!("BUTTON"),
                label,
                WS_TABSTOP | WINDOW_STYLE(BS_PUSHBUTTON as u32),
                ask_x,
                top,
                ask_w,
                button_h,
                ASK_ID as usize,
            ) {
                set_font(c, gui_font);
            }
        }
        let ok = WS_TABSTOP | WINDOW_STYLE(BS_DEFPUSHBUTTON as u32);
        if let Ok(c) = child(
            w!("BUTTON"),
            "&OK",
            ok,
            ok_x,
            top,
            80,
            button_h,
            IDOK.0 as usize,
        ) {
            set_font(c, gui_font);
        }

        // Shown without taking the focus unless the spec asks for it (CB-138, CB-139).
        let _ = ShowWindow(
            hwnd,
            if spec.activate {
                SW_SHOW
            } else {
                SW_SHOWNOACTIVATE
            },
        );
        windows.insert(spec.kind, hwnd);
    }
    Ok(())
}

/// [`Sounder`] that plays the beeps of a [`Sound`] on a worker thread, one sound after the other
/// (`Beep` blocks for its duration).
#[derive(Debug)]
pub struct BeepSounder {
    tx: Sender<Sound>,
}

impl BeepSounder {
    pub fn start() -> Self {
        let (tx, rx) = channel::<Sound>();
        let _ = thread::Builder::new()
            .name("wyt-beep".into())
            .spawn(move || {
                while let Ok(sound) = rx.recv() {
                    for b in beeps(sound) {
                        // SAFETY: plain FFI call; failure (no sound device) is ignored.
                        unsafe {
                            let _ = Beep(b.hz, b.ms);
                        }
                    }
                }
            });
        Self { tx }
    }
}

impl Sounder for BeepSounder {
    fn play(&mut self, sound: Sound) {
        let _ = self.tx.send(sound);
    }
}

thread_local! {
    static READER: Option<crate::address::AddressReader> = crate::address::AddressReader::new();
}

/// [`Observer`] over `EnumWindows` and `GetForegroundWindow`. The helper runs in the child's
/// session, so these calls see the child's desktop (the service in session 0 cannot).
#[derive(Debug, Clone, Copy, Default)]
pub struct Win32Observer;

impl Observer for Win32Observer {
    fn snapshot(&self) -> Result<Snapshot, String> {
        let windows = Win32Windows::default()
            .windows()
            .map_err(|e| e.to_string())?
            .into_iter()
            .map(|w| {
                // The address bar is read only for browsers (UI Automation is not free), on the
                // thread of the observer: COM is initialized once for it.
                let url = if wyt_platform::is_browser_process(&w.process) {
                    READER.with(|r| r.as_ref().and_then(|r| r.address(w.id)))
                } else {
                    None
                };
                WindowInfo {
                    id: w.id,
                    title: w.title,
                    process: w.process,
                    url,
                    path: w.path,
                }
            })
            .collect();
        let foreground = Win32Input
            .foreground()
            .map_err(|e| e.to_string())?
            .map(|f| f.id);
        Ok(Snapshot {
            windows,
            foreground,
        })
    }
}
