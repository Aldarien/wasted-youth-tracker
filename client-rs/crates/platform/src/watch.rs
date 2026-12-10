//! P3-5.4: windowless "watch" processes (`GetAllWindows` section 2.2, CB-029..033).
//!
//! A watched process (config `watch_process=name=Synthetic Title`) is reported under its
//! synthetic title even when it has no window, so a limit can match it and core can doom it by
//! PID. Core already builds the entries ([`ProcessFilter::build_sample`]); this module only
//! supplies the process snapshot and the name lookup it needs.
//!
//! Name matching (resolves the AHK "process name" weakness): the **image base name** is compared
//! case-insensitively and exactly (`Spotify.exe` matches `spotify.exe`, never `spotify.exe.bak`
//! or a path). The first process in snapshot order wins (CB-032).

use wyt_core::{ProcessFilter, RawWindow, Window};

use crate::error::Result;

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct ProcessInfo {
    pub pid: u32,
    /// Image base name, e.g. `notepad.exe`.
    pub name: String,
    /// Terminal-services session the process runs in, when known.
    pub session: Option<u32>,
}

pub trait ProcessLister {
    /// Snapshot of all running processes.
    fn processes(&self) -> Result<Vec<ProcessInfo>>;
}

/// PID of the first process whose image name equals `name` (case-insensitive).
pub fn first_pid_by_name(processes: &[ProcessInfo], name: &str) -> Option<u32> {
    processes
        .iter()
        .find(|p| p.pid != 0 && p.name.eq_ignore_ascii_case(name))
        .map(|p| p.pid)
}

/// Build one sample from the window list and one process snapshot (CB-020..034). The snapshot is
/// taken once per sample so every watched entry sees a consistent process table.
pub fn sample_with_watch(
    filter: &ProcessFilter,
    windows: &[RawWindow],
    lister: &dyn ProcessLister,
    sessions: &[u32],
) -> Result<Vec<Window>> {
    let mut procs = lister.processes()?;
    // A watched process of another account must not count for this one (CB-310).
    if !sessions.is_empty() {
        procs.retain(|p| p.session.is_some_and(|s| sessions.contains(&s)));
    }
    Ok(filter.build_sample(windows, |name| first_pid_by_name(&procs, name)))
}

#[cfg(test)]
mod tests {
    use super::*;
    use wyt_core::Config;

    struct Fixed(Vec<ProcessInfo>);
    impl ProcessLister for Fixed {
        fn processes(&self) -> Result<Vec<ProcessInfo>> {
            Ok(self.0.clone())
        }
    }

    fn p(pid: u32, name: &str) -> ProcessInfo {
        ProcessInfo {
            pid,
            name: name.into(),
            session: Some(1),
        }
    }

    fn filter(pairs: &[(&str, &str)]) -> ProcessFilter {
        let mut c = Config::default();
        assert!(c.apply(pairs.iter().copied()).is_empty());
        c.filter
    }

    #[test]
    fn matches_case_insensitively_and_exactly() {
        let procs = [p(5, "Spotify.EXE"), p(6, "spotify.exe.bak")];
        assert_eq!(first_pid_by_name(&procs, "spotify.exe"), Some(5));
        assert_eq!(first_pid_by_name(&procs, "spotify"), None);
        assert_eq!(first_pid_by_name(&[], "a.exe"), None);
    }

    #[test]
    fn cb032_first_instance_wins() {
        let procs = [p(9, "a.exe"), p(3, "a.exe")];
        assert_eq!(first_pid_by_name(&procs, "a.exe"), Some(9));
    }

    #[test]
    fn idle_process_pid_zero_is_ignored() {
        assert_eq!(first_pid_by_name(&[p(0, "a.exe")], "a.exe"), None);
    }

    #[test]
    fn cb029_windowless_watched_process_gets_synthetic_entry() {
        let f = filter(&[("watch_process", "a.exe=A")]);
        let sample = sample_with_watch(&f, &[], &Fixed(vec![p(42, "A.exe")]), &[]).unwrap();
        assert_eq!(sample.len(), 1);
        assert_eq!(sample[0].title, "A");
        assert_eq!(sample[0].pid, Some(42));
        assert!(sample[0].ids.is_empty());
    }

    #[test]
    fn cb310_a_watched_process_of_another_session_does_not_count() {
        let f = filter(&[("watch_process", "a.exe=A")]);
        let procs = Fixed(vec![p(42, "a.exe")]);
        assert_eq!(sample_with_watch(&f, &[], &procs, &[1]).unwrap().len(), 1);
        assert!(sample_with_watch(&f, &[], &procs, &[2]).unwrap().is_empty());
    }

    #[test]
    fn cb030_not_running_adds_nothing() {
        let f = filter(&[("watch_process", "a.exe=A")]);
        assert!(sample_with_watch(&f, &[], &Fixed(vec![p(1, "b.exe")]), &[])
            .unwrap()
            .is_empty());
    }

    #[test]
    fn cb031_existing_window_with_same_title_gains_pid() {
        let f = filter(&[("watch_process", "a.exe=A")]);
        let win = RawWindow {
            id: 7,
            title: "A".into(),
            process: "other.exe".into(),
            path: None,
        };
        let sample = sample_with_watch(&f, &[win], &Fixed(vec![p(42, "a.exe")]), &[]).unwrap();
        assert_eq!(sample.len(), 1);
        assert_eq!(sample[0].ids, vec![7]);
        assert_eq!(sample[0].pid, Some(42));
        assert_eq!(sample[0].process, "other.exe");
    }
}
