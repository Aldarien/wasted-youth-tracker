//! What the helper windows say and when (CB-055..CB-057, CB-138..CB-147), as plain data behind
//! two small traits. The Win32 adapters in `win.rs` only draw a [`DialogSpec`] and beep.

use wyt_ipc::{LimitRow, StatusRow};
use wyt_platform::{CloseOutcome, ProcessKiller, WindowCloser};

use crate::format::{order_status_rows, render_table, status_cells, visible_rows, STATUS_HEADERS};
use crate::{Observer, Ui};

pub const APP_NAME: &str = "Wasted Youth Tracker";

/// The four windows; showing one replaces the previous instance (section 6 intro).
#[derive(Debug, Clone, Copy, PartialEq, Eq, Hash)]
pub enum DialogKind {
    TimeLow,
    TimeUp,
    Status,
    Error,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Placement {
    /// Top left at X42 Y42 (CB-138).
    TopLeft,
    /// Horizontally centred at Y42 (CB-139).
    TopCenter,
    /// Left to the system.
    Default,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Sound {
    TimeLow,
    TimeUp,
    Error,
}

/// One tone of a [`Sound`] (`SoundBeep freq, ms`).
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct Beep {
    pub hz: u32,
    pub ms: u32,
}

/// The beeps of a sound (CB-141..CB-143). Decision (P3-9.4): plain `Beep` tones at the AHK
/// frequencies, no bundled audio and no system sound scheme. The tones keep parity with the AHK
/// client, add no files to the MSI and do not depend on the child's sound scheme.
pub fn beeps(sound: Sound) -> Vec<Beep> {
    match sound {
        Sound::TimeLow => vec![Beep { hz: 523, ms: 500 }],
        Sound::TimeUp => vec![Beep { hz: 1000, ms: 500 }; 3],
        Sound::Error => vec![Beep { hz: 2000, ms: 1000 }],
    }
}

/// Everything an adapter needs to draw one window.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct DialogSpec {
    pub kind: DialogKind,
    pub title: String,
    /// Line above the table (`Time is low for:`).
    pub message: Option<String>,
    /// Monospace table or text, CRLF separated; empty for a message-only window.
    pub body: String,
    /// Lines of `body` the control shows without scrolling (header plus table rows).
    pub visible_lines: usize,
    pub always_on_top: bool,
    pub placement: Placement,
    /// Take the focus (false: shown without activating, CB-138/139).
    pub activate: bool,
    /// Wide control (CB-147: 700 px for the error text; also the status table).
    pub wide: bool,
    /// A second button next to OK (the label), for "ask for more time".
    pub extra_button: Option<String>,
}

fn title(suffix: &str) -> String {
    format!("{APP_NAME} {} - {suffix}", env!("CARGO_PKG_VERSION"))
}

/// The windows the message is about, one per line (each title once), for the child to read.
fn limit_rows_body(rows: &[LimitRow]) -> (String, usize) {
    let mut titles: Vec<&str> = Vec::new();
    for r in rows {
        if !titles.contains(&r.title.as_str()) {
            titles.push(&r.title);
        }
    }
    if titles.is_empty() {
        return (String::new(), 0);
    }
    let body = titles
        .iter()
        .map(|t| format!("  \u{2022} {t}"))
        .collect::<Vec<_>>()
        .join("\r\n");
    (body, visible_rows(titles.len()))
}

/// CB-138.
pub fn time_low_spec(rows: &[LimitRow]) -> DialogSpec {
    let (body, visible_lines) = limit_rows_body(rows);
    DialogSpec {
        kind: DialogKind::TimeLow,
        title: title("Time is almost up"),
        message: Some("Your time is almost up for:".into()),
        body,
        visible_lines,
        always_on_top: true,
        placement: Placement::TopLeft,
        activate: false,
        wide: false,
        extra_button: None,
    }
}

/// CB-139. `message` replaces the default line (offline notice).
pub fn time_up_spec(rows: &[LimitRow], message: Option<&str>) -> DialogSpec {
    let (body, visible_lines) = limit_rows_body(rows);
    DialogSpec {
        kind: DialogKind::TimeUp,
        title: title("Time is up"),
        message: Some(message.unwrap_or("Your time is up for:").to_owned()),
        // Something to ask for only when windows are about to close.
        extra_button: (!rows.is_empty()).then(|| "Ask for more &time".to_owned()),
        body,
        visible_lines,
        always_on_top: true,
        placement: Placement::TopCenter,
        activate: false,
        wide: false,
    }
}

/// Windows of blocked sites or programs, announced when a notification cannot be shown. The
/// message is one line and the titles are a list of their own: a message with line breaks does not
/// fit its label and was cut off.
pub fn blocked_spec(titles: &[String]) -> DialogSpec {
    DialogSpec {
        kind: DialogKind::TimeUp,
        title: title("Blocked"),
        message: Some("This is blocked here and will be closed:".to_owned()),
        body: titles.join("\n"),
        visible_lines: titles.len().clamp(1, 6),
        always_on_top: true,
        placement: Placement::TopCenter,
        activate: false,
        wide: true,
        extra_button: None,
    }
}

/// The XML of a Windows notification with a title and a line of text.
pub fn toast_xml(title: &str, text: &str) -> String {
    let esc = |s: &str| {
        s.replace('&', "&amp;")
            .replace('<', "&lt;")
            .replace('>', "&gt;")
            .replace('"', "&quot;")
    };
    format!(
        "<toast><visual><binding template=\"ToastGeneric\"><text>{}</text><text>{}</text></binding></visual></toast>",
        esc(title),
        esc(text)
    )
}

/// The text of the notification for blocked windows: what is blocked, one title per line.
pub fn blocked_text(titles: &[String]) -> String {
    let shown: Vec<String> = titles
        .iter()
        .take(3)
        .map(|t| t.chars().take(80).collect())
        .collect();
    let more = titles.len().saturating_sub(shown.len());
    let mut text = format!("{} will be closed.", shown.join(", "));
    if more > 0 {
        text.push_str(&format!(" And {more} more."));
    }
    text
}

/// The session will end soon: the message, and (when the parent can be asked) a button for it.
pub fn ending_spec(message: &str, can_ask: bool) -> DialogSpec {
    DialogSpec {
        kind: DialogKind::TimeUp,
        title: title("Time Up"),
        message: Some(message.to_owned()),
        body: String::new(),
        visible_lines: 0,
        always_on_top: true,
        placement: Placement::TopCenter,
        activate: true,
        wide: true,
        extra_button: can_ask.then(|| "Ask for more &time".to_owned()),
    }
}

/// CB-140, CB-144.
pub fn status_spec(rows: &[StatusRow]) -> DialogSpec {
    let cells: Vec<Vec<String>> = order_status_rows(rows).iter().map(status_cells).collect();
    DialogSpec {
        kind: DialogKind::Status,
        title: title("Status"),
        message: None,
        body: render_table(&STATUS_HEADERS, &cells),
        visible_lines: visible_rows(cells.len()) + 1,
        always_on_top: false,
        placement: Placement::Default,
        activate: true,
        wide: true,
        extra_button: None,
    }
}

/// CB-147.
pub fn error_spec(text: &str) -> DialogSpec {
    DialogSpec {
        kind: DialogKind::Error,
        title: title("Error"),
        message: None,
        body: text.replace("\r\n", "\n").replace('\n', "\r\n"),
        visible_lines: 10,
        always_on_top: true,
        placement: Placement::Default,
        activate: true,
        wide: true,
        extra_button: None,
    }
}

/// Draws windows. `show` replaces an open window of the same kind; `OK`/`Escape` on the window
/// destroys it by itself (CB-146).
pub trait Surface {
    fn show(&mut self, spec: &DialogSpec) -> Result<(), String>;
    fn destroy(&mut self, kind: DialogKind);
    /// A system notification with a title and a line of text. Surfaces that cannot show one say
    /// so, and the caller uses a window instead.
    fn notify(&mut self, _title: &str, _text: &str) -> Result<(), String> {
        Err("this surface has no notifications".into())
    }
}

/// Plays a sound without blocking the pipe loop.
pub trait Sounder {
    fn play(&mut self, sound: Sound);
}

/// Development stand-in (Linux, or a dry run): writes what it would draw.
#[derive(Debug)]
pub struct LogSurface<W: std::io::Write>(pub W);

impl<W: std::io::Write> Surface for LogSurface<W> {
    fn show(&mut self, s: &DialogSpec) -> Result<(), String> {
        let msg = s.message.as_deref().unwrap_or("");
        writeln!(self.0, "[{}] {msg}\n{}", s.title, s.body).map_err(|e| e.to_string())
    }

    fn destroy(&mut self, kind: DialogKind) {
        let _ = writeln!(self.0, "[destroy {kind:?}]");
    }
}

/// A [`Sounder`] that stays silent.
#[derive(Debug, Clone, Copy)]
pub struct Silent;

impl Sounder for Silent {
    fn play(&mut self, _: Sound) {}
}

/// [`Ui`] over a [`Surface`], a [`Sounder`] and a [`WindowCloser`].
pub struct GuiUi<S: Surface, P: Sounder, C: WindowCloser + ProcessKiller> {
    pub surface: S,
    pub sounder: P,
    pub closer: C,
    /// Enumerates this session's windows for the service (`ListWindows`).
    pub observer: Box<dyn Observer + Send>,
    /// Show `ShowError` text (P3-9.5): switched by the service (`ShowErrors`, debug mode only).
    /// Otherwise errors go to `log` and the child sees nothing.
    pub show_errors: bool,
    pub log: Box<dyn FnMut(&str) + Send>,
}

impl<S: Surface, P: Sounder, C: WindowCloser + ProcessKiller> std::fmt::Debug for GuiUi<S, P, C> {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.debug_struct("GuiUi")
            .field("show_errors", &self.show_errors)
            .finish_non_exhaustive()
    }
}

impl<S: Surface, P: Sounder, C: WindowCloser + ProcessKiller> Ui for GuiUi<S, P, C> {
    /// The service sends a warning only for newly warned limits (CB-051/052); an empty list
    /// means no limit is low any more: destroy (CB-055).
    fn show_warning(&mut self, rows: &[LimitRow]) -> Result<(), String> {
        if rows.is_empty() {
            self.surface.destroy(DialogKind::TimeLow);
            return Ok(());
        }
        self.surface.show(&time_low_spec(rows))?;
        self.sounder.play(Sound::TimeLow);
        Ok(())
    }

    /// Empty rows without a message destroy the window (CB-056); with a message (offline
    /// notice) the window is shown with the three beeps (CB-057, section 6.1).
    fn show_time_up(&mut self, rows: &[LimitRow], message: Option<&str>) -> Result<(), String> {
        if rows.is_empty() && message.is_none() {
            self.surface.destroy(DialogKind::TimeUp);
            return Ok(());
        }
        self.surface.show(&time_up_spec(rows, message))?;
        self.sounder.play(Sound::TimeUp);
        Ok(())
    }

    fn show_ending(&mut self, message: &str, can_ask: bool) -> Result<(), String> {
        self.surface.show(&ending_spec(message, can_ask))?;
        self.sounder.play(Sound::TimeUp);
        Ok(())
    }

    fn show_status(&mut self, rows: &[StatusRow]) -> Result<(), String> {
        self.surface.show(&status_spec(rows))
    }

    fn set_show_errors(&mut self, enabled: bool) {
        self.show_errors = enabled;
    }

    fn show_error(&mut self, text: &str) -> Result<(), String> {
        if !self.show_errors {
            (self.log)(text);
            return Ok(());
        }
        self.surface.show(&error_spec(text))?;
        self.sounder.play(Sound::Error);
        Ok(())
    }

    /// A system notification, which is what the child expects and can read; a window (with the
    /// beeps) only when Windows would not show one.
    fn show_blocked(&mut self, titles: &[String]) -> Result<(), String> {
        match self.surface.notify("Blocked here", &blocked_text(titles)) {
            Ok(()) => Ok(()),
            Err(why) => {
                (self.log)(&format!("no notification ({why}): showing a window"));
                self.surface.show(&blocked_spec(titles))?;
                self.sounder.play(Sound::TimeUp);
                Ok(())
            }
        }
    }

    fn list_windows(&mut self) -> Result<crate::Snapshot, String> {
        self.observer.snapshot()
    }

    fn close_window(&mut self, hwnd: u64, title: &str) -> Result<(), String> {
        match self.closer.close(hwnd, title) {
            Ok(CloseOutcome::Posted) => Ok(()),
            // A guard mismatch or a vanished window is an outcome, not a failure (CB-088/089).
            Ok(other) => {
                (self.log)(&format!("close {hwnd} '{title}': {other:?}"));
                Ok(())
            }
            Err(e) => Err(e.to_string()),
        }
    }

    /// The window survived the polite close: end the program that owns it. Protected programs are
    /// refused by the adapter; a window that is already gone is an outcome, not a failure.
    fn kill_window(&mut self, hwnd: u64, title: &str) -> Result<(), String> {
        match self.closer.kill_window_owner(hwnd) {
            Ok(()) => {
                (self.log)(&format!("ended the program of {hwnd} '{title}'"));
                Ok(())
            }
            Err(e) if e.kind == wyt_platform::ErrorKind::NotFound => {
                (self.log)(&format!("kill {hwnd} '{title}': the window is gone"));
                Ok(())
            }
            Err(e) => Err(e.to_string()),
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::sync::{Arc, Mutex};
    use wyt_platform::FakeDesktop;

    type Shared = Arc<Mutex<Vec<String>>>;

    #[derive(Default, Clone)]
    struct Rec(Shared);
    impl Rec {
        fn push(&self, s: String) {
            self.0.lock().unwrap().push(s);
        }
        fn all(&self) -> Vec<String> {
            self.0.lock().unwrap().clone()
        }
    }
    impl Surface for Rec {
        fn show(&mut self, s: &DialogSpec) -> Result<(), String> {
            self.push(format!("show {:?}", s.kind));
            Ok(())
        }
        fn destroy(&mut self, k: DialogKind) {
            self.push(format!("destroy {k:?}"));
        }
        /// Notifications work, except for a text that says otherwise (to test the fallback).
        fn notify(&mut self, title: &str, text: &str) -> Result<(), String> {
            if text.contains("NO-TOAST") {
                return Err("refused".into());
            }
            self.push(format!("notify {title}: {text}"));
            Ok(())
        }
    }
    impl Sounder for Rec {
        fn play(&mut self, s: Sound) {
            self.push(format!("sound {s:?}"));
        }
    }

    fn ui(show_errors: bool, closer: FakeDesktop) -> (GuiUi<Rec, Rec, FakeDesktop>, Rec, Shared) {
        let rec = Rec::default();
        let logs = Shared::default();
        let l = logs.clone();
        let ui = GuiUi {
            surface: rec.clone(),
            sounder: rec.clone(),
            closer,
            observer: Box::new(FakeDesktop::new()),
            show_errors,
            log: Box::new(move |s| l.lock().unwrap().push(s.to_owned())),
        };
        (ui, rec, logs)
    }

    fn lr(id: u32, t: &str) -> LimitRow {
        LimitRow {
            limit_id: id,
            title: t.into(),
        }
    }

    #[test]
    fn sounds_match_ahk() {
        // CB-141..CB-143
        assert_eq!(beeps(Sound::TimeLow), [Beep { hz: 523, ms: 500 }]);
        assert_eq!(beeps(Sound::TimeUp), [Beep { hz: 1000, ms: 500 }; 3]);
        assert_eq!(beeps(Sound::Error), [Beep { hz: 2000, ms: 1000 }]);
    }

    #[test]
    fn time_low_dialog_shape() {
        // CB-138
        let s = time_low_spec(&[lr(3, "Game")]);
        assert_eq!(
            s.title,
            format!(
                "Wasted Youth Tracker {} - Time is almost up",
                env!("CARGO_PKG_VERSION")
            )
        );
        assert_eq!(s.message.as_deref(), Some("Your time is almost up for:"));
        assert!(s.always_on_top && !s.activate);
        assert_eq!(s.placement, Placement::TopLeft);
        assert!(s.body.contains("\u{2022} Game"), "{}", s.body);
    }

    #[test]
    fn time_up_dialog_lists_every_doomed_window() {
        // CB-139, CB-047
        let s = time_up_spec(&[lr(1, "T"), lr(2, "T")], None);
        assert_eq!(s.message.as_deref(), Some("Your time is up for:"));
        assert_eq!(s.placement, Placement::TopCenter);
        assert!(s.always_on_top && !s.activate);
        // the same title twice is one line, and the child can ask for more time
        assert_eq!(s.body.lines().count(), 1);
        assert!(s.extra_button.is_some());
        assert!(time_up_spec(&[], Some("offline")).extra_button.is_none());
        assert_eq!(
            time_up_spec(&[], Some("offline")).message.as_deref(),
            Some("offline")
        );
    }

    #[test]
    fn status_dialog_shape() {
        // CB-140
        let s = status_spec(&[]);
        assert!(s.title.ends_with(" - Status"));
        assert!(s.message.is_none() && !s.always_on_top && s.activate);
        assert!(s.body.starts_with("Lock"), "{}", s.body);
    }

    #[test]
    fn error_dialog_shape() {
        // CB-147
        let s = error_spec("a\nb");
        assert!(s.always_on_top && s.wide && s.activate);
        assert_eq!(s.body, "a\r\nb");
    }

    #[test]
    fn warning_shows_with_one_beep_and_empty_destroys() {
        // CB-051, CB-055
        let (mut u, rec, _) = ui(false, FakeDesktop::new());
        u.show_warning(&[lr(1, "G")]).unwrap();
        u.show_warning(&[]).unwrap();
        assert_eq!(
            rec.all(),
            ["show TimeLow", "sound TimeLow", "destroy TimeLow"]
        );
    }

    #[test]
    fn time_up_shows_with_beeps_and_empty_destroys() {
        // CB-057, CB-056
        let (mut u, rec, _) = ui(false, FakeDesktop::new());
        u.show_time_up(&[lr(1, "G")], None).unwrap();
        u.show_time_up(&[], None).unwrap();
        u.show_time_up(&[], Some("offline")).unwrap();
        assert_eq!(
            rec.all(),
            [
                "show TimeUp",
                "sound TimeUp",
                "destroy TimeUp",
                "show TimeUp",
                "sound TimeUp"
            ]
        );
    }

    #[test]
    fn status_is_silent() {
        // CB-058
        let (mut u, rec, _) = ui(false, FakeDesktop::new());
        u.show_status(&[]).unwrap();
        assert_eq!(rec.all(), ["show Status"]);
    }

    #[test]
    fn errors_are_shown_only_when_enforcement_is_disabled() {
        // CB-014, CB-143, CB-147
        let (mut off, rec, logs) = ui(false, FakeDesktop::new());
        off.show_error("boom").unwrap();
        assert!(rec.all().is_empty());
        assert_eq!(*logs.lock().unwrap(), ["boom"]);
        let (mut on, rec, _) = ui(true, FakeDesktop::new());
        on.show_error("boom").unwrap();
        assert_eq!(rec.all(), ["show Error", "sound Error"]);
    }

    #[test]
    fn the_service_switches_error_windows_on_and_off() {
        // CB-014, CB-147
        let (mut u, rec, _) = ui(false, FakeDesktop::new());
        u.set_show_errors(true);
        u.show_error("a").unwrap();
        u.set_show_errors(false);
        u.show_error("b").unwrap();
        assert_eq!(rec.all(), ["show Error", "sound Error"]);
    }

    #[test]
    fn blocked_windows_are_announced_by_a_notification_without_a_window_or_beeps() {
        let (mut u, rec, _) = ui(false, FakeDesktop::new());
        u.show_blocked(&["What does tbtyi mean? - LibreWolf".to_owned()])
            .unwrap();
        assert_eq!(
            rec.all(),
            vec!["notify Blocked here: What does tbtyi mean? - LibreWolf will be closed."]
        );
    }

    #[test]
    fn without_a_notification_blocked_windows_get_a_readable_window_and_a_log_line() {
        let (mut u, rec, logs) = ui(false, FakeDesktop::new());
        u.show_blocked(&["NO-TOAST page".to_owned()]).unwrap();
        assert_eq!(rec.all(), vec!["show TimeUp", "sound TimeUp"]);
        assert!(logs.lock().unwrap()[0].contains("refused"));
    }

    #[test]
    fn the_blocked_window_has_its_own_title_a_one_line_message_and_the_titles_as_a_list() {
        let spec = blocked_spec(&["One".to_owned(), "Two".to_owned()]);
        assert!(spec.title.contains("Blocked"), "{}", spec.title);
        assert!(!spec.message.as_deref().unwrap().contains('\n'));
        assert_eq!(spec.body, "One\nTwo");
        assert_eq!(spec.visible_lines, 2);
        assert_eq!(blocked_spec(&[]).visible_lines, 1);
        let many: Vec<String> = (0..20).map(|i| i.to_string()).collect();
        assert_eq!(blocked_spec(&many).visible_lines, 6);
    }

    #[test]
    fn the_notification_text_is_short_and_the_xml_is_escaped() {
        let titles: Vec<String> = ["A", "B", "C", "D", "E"]
            .iter()
            .map(|s| (*s).to_owned())
            .collect();
        assert_eq!(blocked_text(&titles), "A, B, C will be closed. And 2 more.");
        assert!(blocked_text(&["x".repeat(200)]).len() < 100);
        let xml = toast_xml("a & b", "<c> \"d\"");
        assert!(
            xml.contains("a &amp; b") && xml.contains("&lt;c&gt; &quot;d&quot;"),
            "{xml}"
        );
    }

    #[test]
    fn close_window_uses_the_guard() {
        // CB-086, CB-088
        let d = FakeDesktop::new();
        d.add_process(10, "notepad.exe");
        d.add_window(1, "Notepad", 10);
        let (mut u, _, logs) = ui(false, d);
        u.close_window(1, "Other").unwrap();
        assert!(u.closer.closed().is_empty());
        assert_eq!(logs.lock().unwrap().len(), 1);
        u.close_window(1, "Notepad").unwrap();
        assert_eq!(u.closer.closed(), vec![1]);
    }
}
