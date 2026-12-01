//! The per-session helper (P3-8.2): connects to the service pipe, says who it is, and executes
//! what the service asks on the child's desktop. The windows are in [`dialog`] (pure) and `win` (Win32); this crate has the
//! protocol loop, the [`Ui`] trait and a placeholder implementation that only logs.
//!
//! What the helper reports about itself (`Hello`) is a claim. The service identifies the helper
//! from the pipe client's token and ignores the claim (`wyt-service` `hub`).

pub mod dialog;
pub mod format;
#[cfg(windows)]
pub mod win;

use std::io::{Read, Write};

use wyt_ipc::{
    read_message, write_message, AccountClaim, CodecError, HelperMessage, LimitRow, ServiceMessage,
    StatusRow,
};
use wyt_platform::{CloseOutcome, WindowCloser};

/// What the helper can show or do on the child's desktop.
pub trait Ui {
    fn show_warning(&mut self, rows: &[LimitRow]) -> Result<(), String>;
    fn show_time_up(&mut self, rows: &[LimitRow], message: Option<&str>) -> Result<(), String>;
    fn show_status(&mut self, rows: &[StatusRow]) -> Result<(), String>;
    fn show_error(&mut self, text: &str) -> Result<(), String>;
    /// Switch error windows on or off (`ShowErrors`; P3-9.5).
    fn set_show_errors(&mut self, enabled: bool);
    /// Ask the window to close; `title` is the guard to re-check.
    fn close_window(&mut self, hwnd: u64, title: &str) -> Result<(), String>;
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
        ServiceMessage::ShowError { text } => ui.show_error(text),
        ServiceMessage::ShowErrors { enabled } => {
            ui.set_show_errors(*enabled);
            Ok(())
        }
        ServiceMessage::CloseWindow { hwnd, title } => ui.close_window(*hwnd, title),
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
            message.unwrap_or("Time is up for:"),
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
}
