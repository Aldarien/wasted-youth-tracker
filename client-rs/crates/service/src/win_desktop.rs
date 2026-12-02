//! The real desktop: the Win32 adapters from `wyt-platform` bundled into one object.

use wyt_core::{RawWindow, WindowLookup};
use wyt_platform::win::{Win32Control, Win32Processes, Win32Windows};
use wyt_platform::{
    CloseOutcome, ProcessInfo, ProcessKiller, ProcessLister, Result, WindowCloser, WindowEnumerator,
};

#[derive(Debug, Default)]
pub struct WinDesktop {
    windows: Win32Windows,
    control: Win32Control,
    processes: Win32Processes,
}

impl WindowEnumerator for WinDesktop {
    fn windows(&self) -> Result<Vec<RawWindow>> {
        self.windows.windows()
    }

    fn windows_in_sessions(&self, sessions: &[u32]) -> Result<Vec<RawWindow>> {
        self.windows.windows_in_sessions(sessions)
    }
}

impl WindowLookup for WinDesktop {
    fn title(&self, id: u64) -> Option<String> {
        self.windows.title(id)
    }
}

impl ProcessLister for WinDesktop {
    fn processes(&self) -> Result<Vec<ProcessInfo>> {
        self.processes.processes()
    }
}

impl WindowCloser for WinDesktop {
    fn close(&self, id: u64, expected_title: &str) -> Result<CloseOutcome> {
        self.control.close(id, expected_title)
    }
}

impl ProcessKiller for WinDesktop {
    fn kill_pid(&self, pid: u32) -> Result<()> {
        self.control.kill_pid(pid)
    }

    fn kill_window_owner(&self, id: u64) -> Result<()> {
        self.control.kill_window_owner(id)
    }
}
