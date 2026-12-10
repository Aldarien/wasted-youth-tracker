//! In-memory fakes of every adapter trait, for tests of downstream crates (service, enforcement
//! wiring). One shared [`FakeDesktop`] models windows and processes so that closing a window or
//! killing a process has consistent effects on enumeration, lookup and watch detection.

use std::sync::{Mutex, MutexGuard};
use std::time::Duration;

use wyt_core::{RawWindow, WindowLookup};

use crate::control::{guard, is_protected_process, CloseOutcome, ProcessKiller, WindowCloser};
use crate::error::{ErrorKind, PlatformError, Result};
use crate::input::{ForegroundSource, ForegroundWindow, IdleSource};
use crate::watch::{ProcessInfo, ProcessLister};
use crate::windows_enum::WindowEnumerator;

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct FakeWindow {
    pub id: u64,
    pub title: String,
    pub pid: u32,
    /// Terminal-services session the window is on (`None`: seen from every session filter).
    pub session: Option<u32>,
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct FakeProcess {
    pub pid: u32,
    pub name: String,
}

#[derive(Debug, Default)]
struct State {
    windows: Vec<FakeWindow>,
    processes: Vec<FakeProcess>,
    foreground: Option<u64>,
    idle: Duration,
    /// When true a posted `WM_CLOSE` is ignored; default false: the window closes.
    stubborn: bool,
    closed: Vec<u64>,
    killed: Vec<u32>,
}

#[derive(Debug, Default)]
pub struct FakeDesktop {
    state: Mutex<State>,
}

impl FakeDesktop {
    pub fn new() -> Self {
        Self::default()
    }

    fn st(&self) -> MutexGuard<'_, State> {
        self.state.lock().expect("fake desktop lock")
    }

    pub fn add_process(&self, pid: u32, name: &str) -> &Self {
        self.st().processes.push(FakeProcess {
            pid,
            name: name.to_owned(),
        });
        self
    }

    /// Add a window owned by `pid` (the process must be added separately).
    pub fn add_window(&self, id: u64, title: &str, pid: u32) -> &Self {
        self.st().windows.push(FakeWindow {
            id,
            title: title.to_owned(),
            pid,
            session: None,
        });
        self
    }

    /// Like [`Self::add_window`], on the given Terminal-services session.
    pub fn add_window_in_session(&self, id: u64, title: &str, pid: u32, session: u32) -> &Self {
        self.add_window(id, title, pid);
        if let Some(w) = self.st().windows.iter_mut().find(|w| w.id == id) {
            w.session = Some(session);
        }
        self
    }

    pub fn set_title(&self, id: u64, title: &str) {
        if let Some(w) = self.st().windows.iter_mut().find(|w| w.id == id) {
            w.title = title.to_owned();
        }
    }

    pub fn set_foreground(&self, id: Option<u64>) {
        self.st().foreground = id;
    }

    pub fn set_idle(&self, idle: Duration) {
        self.st().idle = idle;
    }

    /// A stubborn window ignores `WM_CLOSE` (e.g. a "save changes?" prompt).
    pub fn set_stubborn(&self, stubborn: bool) {
        self.st().stubborn = stubborn;
    }

    pub fn closed(&self) -> Vec<u64> {
        self.st().closed.clone()
    }

    pub fn killed(&self) -> Vec<u32> {
        self.st().killed.clone()
    }

    fn name_of(st: &State, pid: u32) -> String {
        st.processes
            .iter()
            .find(|p| p.pid == pid)
            .map(|p| p.name.clone())
            .unwrap_or_default()
    }

    fn kill_locked(st: &mut State, pid: u32) -> Result<()> {
        let Some(name) = st
            .processes
            .iter()
            .find(|p| p.pid == pid)
            .map(|p| p.name.clone())
        else {
            return Err(PlatformError::new(ErrorKind::NotFound, "kill_pid"));
        };
        if is_protected_process(&name) {
            return Err(PlatformError::new(ErrorKind::Protected, name));
        }
        st.processes.retain(|p| p.pid != pid);
        st.windows.retain(|w| w.pid != pid);
        st.killed.push(pid);
        Ok(())
    }
}

impl WindowEnumerator for FakeDesktop {
    fn windows(&self) -> Result<Vec<RawWindow>> {
        self.windows_in_sessions(&[])
    }

    fn windows_in_sessions(&self, sessions: &[u32]) -> Result<Vec<RawWindow>> {
        let st = self.st();
        Ok(st
            .windows
            .iter()
            .filter(|w| sessions.is_empty() || w.session.is_some_and(|s| sessions.contains(&s)))
            .map(|w| RawWindow {
                id: w.id,
                title: w.title.clone(),
                process: Self::name_of(&st, w.pid),
                path: None,
            })
            .collect())
    }
}

impl WindowLookup for FakeDesktop {
    fn title(&self, id: u64) -> Option<String> {
        self.st()
            .windows
            .iter()
            .find(|w| w.id == id)
            .map(|w| w.title.clone())
    }
}

impl WindowCloser for FakeDesktop {
    fn close(&self, id: u64, expected_title: &str) -> Result<CloseOutcome> {
        let mut st = self.st();
        let current = st
            .windows
            .iter()
            .find(|w| w.id == id)
            .map(|w| w.title.clone());
        if let Some(outcome) = guard(expected_title, current.as_deref()) {
            return Ok(outcome);
        }
        st.closed.push(id);
        if !st.stubborn {
            st.windows.retain(|w| w.id != id);
        }
        Ok(CloseOutcome::Posted)
    }
}

impl ProcessKiller for FakeDesktop {
    fn kill_pid(&self, pid: u32) -> Result<()> {
        Self::kill_locked(&mut self.st(), pid)
    }

    fn kill_window_owner(&self, id: u64) -> Result<()> {
        let mut st = self.st();
        let Some(pid) = st.windows.iter().find(|w| w.id == id).map(|w| w.pid) else {
            return Err(PlatformError::new(ErrorKind::NotFound, "kill_window_owner"));
        };
        Self::kill_locked(&mut st, pid)
    }
}

impl ProcessLister for FakeDesktop {
    fn processes(&self) -> Result<Vec<ProcessInfo>> {
        Ok(self
            .st()
            .processes
            .iter()
            .map(|p| ProcessInfo {
                pid: p.pid,
                name: p.name.clone(),
                session: None,
            })
            .collect())
    }
}

impl ForegroundSource for FakeDesktop {
    fn foreground(&self) -> Result<Option<ForegroundWindow>> {
        let st = self.st();
        Ok(st
            .foreground
            .and_then(|id| st.windows.iter().find(|w| w.id == id))
            .map(|w| ForegroundWindow {
                id: w.id,
                title: w.title.clone(),
                pid: w.pid,
                process: Self::name_of(&st, w.pid),
            }))
    }
}

impl IdleSource for FakeDesktop {
    fn idle_for(&self) -> Result<Duration> {
        Ok(self.st().idle)
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn desktop() -> FakeDesktop {
        let d = FakeDesktop::new();
        d.add_process(10, "notepad.exe")
            .add_process(11, "csrss.exe")
            .add_window(100, "Untitled - Notepad", 10)
            .add_window(101, "Secret", 11);
        d
    }

    #[test]
    fn enumerates_with_process_names() {
        let raw = desktop().windows().unwrap();
        assert_eq!(raw[0].process, "notepad.exe");
        assert_eq!(raw.len(), 2);
    }

    #[test]
    fn close_posts_when_title_matches_and_removes_window() {
        let d = desktop();
        assert_eq!(
            d.close(100, "Untitled - Notepad").unwrap(),
            CloseOutcome::Posted
        );
        assert_eq!(d.title(100), None);
        assert_eq!(d.closed(), vec![100]);
    }

    #[test]
    fn close_respects_title_guard_and_gone() {
        let d = desktop();
        d.set_title(100, "Other");
        assert_eq!(
            d.close(100, "Untitled - Notepad").unwrap(),
            CloseOutcome::TitleChanged
        );
        assert_eq!(d.close(999, "x").unwrap(), CloseOutcome::Gone);
        assert!(d.closed().is_empty());
    }

    #[test]
    fn stubborn_window_survives_close() {
        let d = desktop();
        d.set_stubborn(true);
        d.close(100, "").unwrap();
        assert!(d.title(100).is_some());
    }

    #[test]
    fn kill_removes_process_and_windows_but_refuses_protected() {
        let d = desktop();
        d.kill_window_owner(100).unwrap();
        assert_eq!(d.title(100), None);
        assert_eq!(d.killed(), vec![10]);
        let err = d.kill_pid(11).unwrap_err();
        assert_eq!(err.kind, ErrorKind::Protected);
        assert_eq!(d.kill_pid(55).unwrap_err().kind, ErrorKind::NotFound);
    }

    #[test]
    fn foreground_and_idle() {
        let d = desktop();
        assert_eq!(d.foreground().unwrap(), None);
        d.set_foreground(Some(100));
        d.set_idle(Duration::from_secs(7));
        assert_eq!(d.foreground().unwrap().unwrap().process, "notepad.exe");
        assert_eq!(d.idle_for().unwrap(), Duration::from_secs(7));
    }
}
