//! The per-session helper (P3-8.2): connects to the service pipe, says who it is, and executes
//! what the service asks on the child's desktop. The windows are in [`dialog`] (pure) and `win` (Win32); this crate has the
//! protocol loop, the [`Ui`] trait and a placeholder implementation that only logs.
//!
//! What the helper reports about itself (`Hello`) is a claim. The service identifies the helper
//! from the pipe client's token and ignores the claim (`wyt-service` `hub`).

#[cfg(windows)]
pub mod address;
pub mod address_match;
pub mod dialog;
pub mod format;
#[cfg(windows)]
pub mod toast;
#[cfg(windows)]
pub mod win;

use std::io::{Read, Write};

use wyt_ipc::{
    encode, read_message, write_message, AccountClaim, CodecError, HelperMessage, LimitRow,
    ServiceMessage, StatusRow, WindowInfo,
};
use wyt_platform::{CloseOutcome, FakeDesktop, ForegroundSource, WindowCloser, WindowEnumerator};

/// The windows of this helper's session at one moment.
#[derive(Debug, Clone, Default, PartialEq, Eq)]
pub struct Snapshot {
    pub windows: Vec<WindowInfo>,
    /// Root owner window that has the focus.
    pub foreground: Option<u64>,
}

/// Looks at the child's desktop from inside the child's session: the only place where the
/// windows of that session can be enumerated (the service runs in session 0 and cannot).
pub trait Observer {
    fn snapshot(&self) -> Result<Snapshot, String>;
}

impl Observer for FakeDesktop {
    fn snapshot(&self) -> Result<Snapshot, String> {
        let windows = WindowEnumerator::windows(self)
            .map_err(|e| e.to_string())?
            .into_iter()
            .map(|w| WindowInfo {
                id: w.id,
                title: w.title,
                process: w.process,
                url: None,
                path: w.path,
            })
            .collect();
        let foreground = ForegroundSource::foreground(self)
            .map_err(|e| e.to_string())?
            .map(|f| f.id);
        Ok(Snapshot {
            windows,
            foreground,
        })
    }
}

const MAX_TITLE_CHARS: usize = 300;
const MAX_PROCESS_CHARS: usize = 260;
const MAX_URL_CHARS: usize = 1000;

/// The reply to `ListWindows`, cut down until it fits one frame (titles first, then the tail of
/// the list; `truncated` says so). A busy desktop must never make the reply unsendable.
pub fn windows_reply(request: u64, snapshot: Snapshot) -> HelperMessage {
    let cut = |s: String, n: usize| {
        if s.chars().count() > n {
            s.chars().take(n).collect()
        } else {
            s
        }
    };
    let mut windows: Vec<WindowInfo> = snapshot
        .windows
        .into_iter()
        .map(|w| WindowInfo {
            id: w.id,
            title: cut(w.title, MAX_TITLE_CHARS),
            process: cut(w.process, MAX_PROCESS_CHARS),
            url: w.url.map(|u| cut(u, MAX_URL_CHARS)),
            path: w.path.map(|p| cut(p, MAX_PROCESS_CHARS)),
        })
        .collect();
    let mut truncated = false;
    loop {
        let msg = HelperMessage::Windows {
            request,
            windows: windows.clone(),
            foreground: snapshot.foreground,
            truncated,
        };
        if windows.is_empty() || encode(&msg).is_ok() {
            return msg;
        }
        truncated = true;
        windows.truncate(windows.len() * 3 / 4);
    }
}

/// What the helper can show or do on the child's desktop.
pub trait Ui {
    fn show_warning(&mut self, rows: &[LimitRow]) -> Result<(), String>;
    fn show_time_up(&mut self, rows: &[LimitRow], message: Option<&str>) -> Result<(), String>;
    fn show_status(&mut self, rows: &[StatusRow]) -> Result<(), String>;
    /// "This is blocked here and will be closed" (`ShowBlocked`). The default is a time-up message.
    fn show_blocked(&mut self, titles: &[String]) -> Result<(), String> {
        self.show_time_up(
            &[],
            Some(&format!(
                "This is blocked here and will be closed:
{}",
                titles.join(
                    "
"
                )
            )),
        )
    }
    fn show_error(&mut self, text: &str) -> Result<(), String>;
    /// Switch error windows on or off (`ShowErrors`; P3-9.5).
    fn set_show_errors(&mut self, enabled: bool);
    /// Ask the window to close; `title` is the guard to re-check.
    fn close_window(&mut self, hwnd: u64, title: &str) -> Result<(), String>;
    /// Terminate the process that owns the window (`KillWindow`), after the guard.
    fn kill_window(&mut self, _hwnd: u64, _title: &str) -> Result<(), String> {
        Err("this helper cannot end programs".into())
    }
    /// Enumerate the windows of this session (`ListWindows`). Implementations that cannot see a
    /// desktop say so; the service then enforces nothing for the account and logs it.
    fn list_windows(&mut self) -> Result<Snapshot, String> {
        Err("this helper cannot list windows".into())
    }
    /// "This account will be signed out soon" (`ShowEnding`); `can_ask` shows the button that asks
    /// the parent for more time. Implementations without a window show it as a time-up message.
    fn show_ending(&mut self, message: &str, _can_ask: bool) -> Result<(), String> {
        self.show_time_up(&[], Some(message))
    }
    /// Lock, sign out or shut down (`EndSession`). The default runs the Windows commands; the
    /// placeholder and the tests replace it.
    fn end_session(&mut self, kind: &str) -> Result<(), String> {
        run_end_session(kind)
    }
}

/// The command that does `kind` (`lock`, `logoff`, `shutdown`), as program and arguments.
pub fn end_session_command(kind: &str) -> Option<(&'static str, &'static [&'static str])> {
    match kind {
        "lock" => Some(("rundll32.exe", &["user32.dll,LockWorkStation"])),
        "logoff" => Some(("shutdown.exe", &["/l"])),
        "shutdown" => Some(("shutdown.exe", &["/s", "/t", "0"])),
        _ => None,
    }
}

fn run_end_session(kind: &str) -> Result<(), String> {
    let (program, args) =
        end_session_command(kind).ok_or_else(|| format!("unknown session end '{kind}'"))?;
    std::process::Command::new(program)
        .args(args)
        .spawn()
        .map(|_| ())
        .map_err(|e| format!("{program} failed: {e}"))
}

/// Ask the service for more time for this account: a short connection of its own to `pipe` that
/// sends [`HelperMessage::RequestTime`] and closes. The service knows who asked from the pipe
/// client's token, so nothing about the account is sent.
pub fn send_time_request(pipe: &str) -> Result<(), String> {
    let file = std::fs::OpenOptions::new()
        .read(true)
        .write(true)
        .open(pipe)
        .map_err(|e| format!("cannot connect to {pipe}: {e}"))?;
    let mut link = StreamLink(file);
    link.send(&HelperMessage::RequestTime)
        .map_err(|e| e.to_string())
}

/// The helper's end of the pipe: any blocking byte stream.
pub trait Link {
    fn send(&mut self, msg: &HelperMessage) -> Result<(), CodecError>;
    fn recv(&mut self) -> Result<ServiceMessage, CodecError>;
}

/// [`Link`] over a `Read + Write` stream (a `File` opened on the named pipe, or a test buffer).
#[derive(Debug)]
pub struct StreamLink<S>(pub S);

impl<S: Read + Write> Link for StreamLink<S> {
    fn send(&mut self, msg: &HelperMessage) -> Result<(), CodecError> {
        write_message(&mut self.0, msg)
    }

    fn recv(&mut self) -> Result<ServiceMessage, CodecError> {
        read_message(&mut self.0)
    }
}

/// How a [`serve`] call ended.
#[derive(Debug)]
pub enum Ended {
    /// The service closed the pipe.
    Disconnected,
    /// The stream broke or the service sent something undecodable.
    Failed(CodecError),
}

/// Execute one message; the reply says whether it worked.
fn execute(ui: &mut dyn Ui, msg: &ServiceMessage) -> Option<HelperMessage> {
    let result = match msg {
        ServiceMessage::ShowWarning { rows } => ui.show_warning(rows),
        ServiceMessage::ShowTimeUp { rows, message } => ui.show_time_up(rows, message.as_deref()),
        ServiceMessage::ShowStatus { rows } => ui.show_status(rows),
        ServiceMessage::ShowBlocked { titles } => ui.show_blocked(titles),
        ServiceMessage::ShowError { text } => ui.show_error(text),
        ServiceMessage::ShowErrors { enabled } => {
            ui.set_show_errors(*enabled);
            Ok(())
        }
        ServiceMessage::CloseWindow { hwnd, title } => ui.close_window(*hwnd, title),
        ServiceMessage::KillWindow { hwnd, title } => ui.kill_window(*hwnd, title),
        ServiceMessage::EndSession { kind } => ui.end_session(kind),
        ServiceMessage::ShowEnding { message, can_ask } => ui.show_ending(message, *can_ask),
        ServiceMessage::ListWindows { request } => {
            return Some(match ui.list_windows() {
                Ok(snapshot) => windows_reply(*request, snapshot),
                Err(message) => HelperMessage::Error { message },
            });
        }
        // `Ack` answers our Hello; nothing to execute and nothing to answer.
        ServiceMessage::Ack => return None,
        ServiceMessage::Error { message } => {
            eprintln!("service reported an error: {message}");
            return None;
        }
    };
    Some(match result {
        Ok(()) => HelperMessage::Ack,
        Err(message) => HelperMessage::Error { message },
    })
}

/// Send `hello`, then execute messages until the pipe ends.
pub fn serve(link: &mut dyn Link, ui: &mut dyn Ui, hello: &HelperMessage) -> Ended {
    if let Err(e) = link.send(hello) {
        return Ended::Failed(e);
    }
    loop {
        let msg = match link.recv() {
            Ok(m) => m,
            Err(CodecError::Closed) => return Ended::Disconnected,
            Err(e) => return Ended::Failed(e),
        };
        if let Some(reply) = execute(ui, &msg) {
            if let Err(e) = link.send(&reply) {
                return Ended::Failed(e);
            }
        }
    }
}

/// The `Hello` for this process. `account` is read from the process's own token by the caller.
pub fn hello(pid: u32, session: u32, account: Option<AccountClaim>) -> HelperMessage {
    HelperMessage::Hello {
        pid,
        session,
        account,
    }
}

/// Placeholder until P3-9: writes what it would show through `out` and closes windows through a
/// [`WindowCloser`].
pub struct PlaceholderUi<C: WindowCloser, W: Write> {
    pub closer: C,
    pub out: W,
}

impl<C: WindowCloser, W: Write> std::fmt::Debug for PlaceholderUi<C, W> {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.debug_struct("PlaceholderUi").finish_non_exhaustive()
    }
}

impl<C: WindowCloser, W: Write> PlaceholderUi<C, W> {
    pub fn new(closer: C, out: W) -> Self {
        Self { closer, out }
    }

    fn line(&mut self, text: &str) -> Result<(), String> {
        writeln!(self.out, "{text}").map_err(|e| e.to_string())?;
        self.out.flush().map_err(|e| e.to_string())
    }

    fn rows(rows: &[LimitRow]) -> String {
        rows.iter()
            .map(|r| format!("{} (limit {})", r.title, r.limit_id))
            .collect::<Vec<_>>()
            .join("; ")
    }
}

impl<C: WindowCloser, W: Write> Ui for PlaceholderUi<C, W> {
    fn show_warning(&mut self, rows: &[LimitRow]) -> Result<(), String> {
        self.line(&format!("TIME LOW: {}", Self::rows(rows)))
    }

    fn show_time_up(&mut self, rows: &[LimitRow], message: Option<&str>) -> Result<(), String> {
        self.line(&format!(
            "TIME UP: {} {}",
            message.unwrap_or("Your time is up for:"),
            Self::rows(rows)
        ))
    }

    fn show_status(&mut self, rows: &[StatusRow]) -> Result<(), String> {
        self.line(&format!("STATUS: {} row(s)", rows.len()))
    }

    fn show_error(&mut self, text: &str) -> Result<(), String> {
        self.line(&format!("ERROR: {text}"))
    }

    fn set_show_errors(&mut self, enabled: bool) {
        let _ = self.line(&format!("SHOW ERRORS: {enabled}"));
    }

    fn close_window(&mut self, hwnd: u64, title: &str) -> Result<(), String> {
        match self.closer.close(hwnd, title) {
            Ok(CloseOutcome::Posted) => self.line(&format!("closing {hwnd} '{title}'")),
            Ok(other) => self.line(&format!("close {hwnd} '{title}': {other:?}")),
            Err(e) => Err(e.to_string()),
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::collections::VecDeque;
    use wyt_platform::FakeDesktop;

    /// Scripted service side: `incoming` is handed out, everything sent is recorded.
    struct FakeLink {
        incoming: VecDeque<Result<ServiceMessage, CodecError>>,
        sent: Vec<HelperMessage>,
        fail_send_after: Option<usize>,
    }

    impl FakeLink {
        fn new(incoming: Vec<Result<ServiceMessage, CodecError>>) -> Self {
            Self {
                incoming: incoming.into(),
                sent: Vec::new(),
                fail_send_after: None,
            }
        }
    }

    impl Link for FakeLink {
        fn send(&mut self, msg: &HelperMessage) -> Result<(), CodecError> {
            if self.fail_send_after == Some(self.sent.len()) {
                return Err(CodecError::Closed);
            }
            self.sent.push(msg.clone());
            Ok(())
        }

        fn recv(&mut self) -> Result<ServiceMessage, CodecError> {
            self.incoming.pop_front().unwrap_or(Err(CodecError::Closed))
        }
    }

    fn ui() -> PlaceholderUi<FakeDesktop, Vec<u8>> {
        PlaceholderUi::new(FakeDesktop::new(), Vec::new())
    }

    fn text(ui: &PlaceholderUi<FakeDesktop, Vec<u8>>) -> String {
        String::from_utf8(ui.out.clone()).unwrap()
    }

    fn row() -> LimitRow {
        LimitRow {
            limit_id: 3,
            title: "Game".into(),
        }
    }

    #[test]
    fn says_hello_first_then_acks_every_executed_message() {
        let mut link = FakeLink::new(vec![
            Ok(ServiceMessage::Ack),
            Ok(ServiceMessage::ShowWarning { rows: vec![row()] }),
            Ok(ServiceMessage::ShowTimeUp {
                rows: vec![],
                message: Some("offline".into()),
            }),
            Ok(ServiceMessage::ShowError {
                text: "boom".into(),
            }),
        ]);
        let mut ui = ui();
        let h = hello(
            7,
            1,
            Some(AccountClaim {
                sid: "S-1".into(),
                name: "kid".into(),
            }),
        );
        let ended = serve(&mut link, &mut ui, &h);
        assert!(matches!(ended, Ended::Disconnected));
        assert_eq!(link.sent[0], h);
        assert_eq!(&link.sent[1..], &vec![HelperMessage::Ack; 3][..]);
        let t = text(&ui);
        assert!(t.contains("TIME LOW: Game (limit 3)"), "{t}");
        assert!(t.contains("TIME UP: offline"), "{t}");
        assert!(t.contains("ERROR: boom"), "{t}");
    }

    #[test]
    fn close_window_goes_through_the_closer_and_reports_failure() {
        let d = FakeDesktop::new();
        d.add_process(10, "notepad.exe");
        d.add_window(1, "Untitled - Notepad", 10);
        let mut ui = PlaceholderUi::new(d, Vec::new());
        let mut link = FakeLink::new(vec![
            Ok(ServiceMessage::CloseWindow {
                hwnd: 1,
                title: "Untitled - Notepad".into(),
            }),
            Ok(ServiceMessage::CloseWindow {
                hwnd: 1,
                title: "Other".into(),
            }),
        ]);
        serve(&mut link, &mut ui, &hello(1, 1, None));
        assert_eq!(ui.closer.closed(), vec![1]);
        // Both replies are Acks: a guard mismatch is an outcome, not an error.
        assert_eq!(&link.sent[1..], &vec![HelperMessage::Ack; 2][..]);
    }

    #[test]
    fn show_errors_message_reaches_the_ui_and_is_acked() {
        // CB-014
        let mut link = FakeLink::new(vec![Ok(ServiceMessage::ShowErrors { enabled: true })]);
        let mut ui = ui();
        serve(&mut link, &mut ui, &hello(1, 1, None));
        assert!(text(&ui).contains("SHOW ERRORS: true"));
        assert_eq!(link.sent[1], HelperMessage::Ack);
    }

    #[test]
    fn a_ui_failure_becomes_an_error_reply_and_the_loop_goes_on() {
        struct Failing;
        impl Ui for Failing {
            fn show_warning(&mut self, _: &[LimitRow]) -> Result<(), String> {
                Err("no desktop".into())
            }
            fn show_time_up(&mut self, _: &[LimitRow], _: Option<&str>) -> Result<(), String> {
                Ok(())
            }
            fn show_status(&mut self, _: &[StatusRow]) -> Result<(), String> {
                Ok(())
            }
            fn show_error(&mut self, _: &str) -> Result<(), String> {
                Ok(())
            }
            fn set_show_errors(&mut self, _: bool) {}
            fn close_window(&mut self, _: u64, _: &str) -> Result<(), String> {
                Ok(())
            }
        }
        let mut link = FakeLink::new(vec![
            Ok(ServiceMessage::ShowWarning { rows: vec![] }),
            Ok(ServiceMessage::ShowError { text: "x".into() }),
        ]);
        serve(&mut link, &mut Failing, &hello(1, 1, None));
        assert_eq!(
            link.sent[1],
            HelperMessage::Error {
                message: "no desktop".into()
            }
        );
        assert_eq!(link.sent[2], HelperMessage::Ack);
    }

    #[test]
    fn a_broken_stream_ends_the_session_with_the_cause() {
        let mut link = FakeLink::new(vec![Err(CodecError::UnsupportedVersion(9))]);
        let ended = serve(&mut link, &mut ui(), &hello(1, 1, None));
        assert!(matches!(
            ended,
            Ended::Failed(CodecError::UnsupportedVersion(9))
        ));
    }

    #[test]
    fn a_failed_hello_is_reported() {
        let mut link = FakeLink::new(vec![]);
        link.fail_send_after = Some(0);
        assert!(matches!(
            serve(&mut link, &mut ui(), &hello(1, 1, None)),
            Ended::Failed(_)
        ));
    }

    #[test]
    fn works_over_a_real_byte_stream() {
        // Service -> helper bytes, then the helper's replies land in `out`.
        let mut wire = Vec::new();
        write_message(&mut wire, &ServiceMessage::ShowStatus { rows: vec![] }).unwrap();
        struct Duplex {
            input: std::io::Cursor<Vec<u8>>,
            out: Vec<u8>,
        }
        impl Read for Duplex {
            fn read(&mut self, b: &mut [u8]) -> std::io::Result<usize> {
                self.input.read(b)
            }
        }
        impl Write for Duplex {
            fn write(&mut self, b: &[u8]) -> std::io::Result<usize> {
                self.out.write(b)
            }
            fn flush(&mut self) -> std::io::Result<()> {
                Ok(())
            }
        }
        let mut link = StreamLink(Duplex {
            input: std::io::Cursor::new(wire),
            out: Vec::new(),
        });
        let ended = serve(&mut link, &mut ui(), &hello(5, 2, None));
        assert!(matches!(ended, Ended::Disconnected));
        let mut sent = link.0.out.as_slice();
        assert!(matches!(
            read_message::<HelperMessage, _>(&mut sent).unwrap(),
            HelperMessage::Hello {
                pid: 5,
                session: 2,
                ..
            }
        ));
        assert_eq!(
            read_message::<HelperMessage, _>(&mut sent).unwrap(),
            HelperMessage::Ack
        );
    }

    /// A [`Ui`] that only knows how to list windows.
    struct Lister(Result<Snapshot, String>);
    impl Ui for Lister {
        fn show_warning(&mut self, _: &[LimitRow]) -> Result<(), String> {
            Ok(())
        }
        fn show_time_up(&mut self, _: &[LimitRow], _: Option<&str>) -> Result<(), String> {
            Ok(())
        }
        fn show_status(&mut self, _: &[StatusRow]) -> Result<(), String> {
            Ok(())
        }
        fn show_error(&mut self, _: &str) -> Result<(), String> {
            Ok(())
        }
        fn set_show_errors(&mut self, _: bool) {}
        fn close_window(&mut self, _: u64, _: &str) -> Result<(), String> {
            Ok(())
        }
        fn list_windows(&mut self) -> Result<Snapshot, String> {
            self.0.clone()
        }
    }

    fn win(id: u64, title: &str) -> WindowInfo {
        WindowInfo {
            id,
            title: title.into(),
            process: "p.exe".into(),
            url: None,
            path: None,
        }
    }

    #[test]
    fn list_windows_is_answered_with_the_request_id_and_the_session_windows() {
        let snap = Snapshot {
            windows: vec![win(1, "Notepad"), win(2, "Game")],
            foreground: Some(2),
        };
        let mut link = FakeLink::new(vec![Ok(ServiceMessage::ListWindows { request: 41 })]);
        let ended = serve(&mut link, &mut Lister(Ok(snap)), &hello(5, 2, None));
        assert!(matches!(ended, Ended::Failed(_) | Ended::Disconnected));
        assert_eq!(
            link.sent[1],
            HelperMessage::Windows {
                request: 41,
                windows: vec![win(1, "Notepad"), win(2, "Game")],
                foreground: Some(2),
                truncated: false,
            }
        );
    }

    #[test]
    fn a_helper_that_cannot_list_answers_with_an_error_not_silence() {
        let mut link = FakeLink::new(vec![Ok(ServiceMessage::ListWindows { request: 1 })]);
        serve(
            &mut link,
            &mut Lister(Err("no desktop".into())),
            &hello(5, 2, None),
        );
        assert_eq!(
            link.sent[1],
            HelperMessage::Error {
                message: "no desktop".into()
            }
        );
    }

    #[test]
    fn a_huge_window_list_is_cut_to_fit_one_frame() {
        let windows: Vec<WindowInfo> = (0..2000).map(|i| win(i, &"x".repeat(400))).collect();
        let reply = windows_reply(
            9,
            Snapshot {
                windows,
                foreground: None,
            },
        );
        assert!(encode(&reply).is_ok());
        match reply {
            HelperMessage::Windows {
                request,
                windows,
                truncated,
                ..
            } => {
                assert_eq!(request, 9);
                assert!(truncated);
                assert!(!windows.is_empty() && windows.len() < 2000);
                assert!(windows
                    .iter()
                    .all(|w| w.title.chars().count() <= MAX_TITLE_CHARS));
            }
            other => panic!("{other:?}"),
        }
    }

    #[test]
    fn the_fake_desktop_observer_reports_windows_and_focus() {
        let d = FakeDesktop::new();
        d.add_process(10, "notepad.exe");
        d.add_window(1, "Notepad", 10);
        let s = d.snapshot().unwrap();
        assert_eq!(s.windows.len(), 1);
        assert_eq!(s.windows[0].process, "notepad.exe");
    }
}
