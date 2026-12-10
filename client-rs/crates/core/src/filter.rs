//! Ignore/watch process filtering (P3-4.4) and the client config built from server key/value
//! pairs.
//!
//! Spec: `docs/client-behavior.md` section 1 (defaults, `RequestConfig` L463-L500) and section 2
//! (`GetAllWindows` L139-L189).

use std::collections::{BTreeMap, BTreeSet};

use crate::doom::DoomSettings;
use crate::warn::DEFAULT_WARN_SECONDS;

/// Process names that are never reported or closed by default (CB-002). The Rust binaries replace
/// the AHK ones (`AutoHotkey.exe`, `Wasted Youth Tracker.exe`).
pub const DEFAULT_IGNORE_PROCESSES: [&str; 4] = [
    "explorer.exe",
    "wyt-service.exe",
    "wyt-helper.exe",
    "LogiOverlay.exe",
];

/// Client configuration with the AHK defaults (CB-001).
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct Config {
    pub sample_interval_seconds: i64,
    pub grace_period_seconds: i64,
    pub kill_after_seconds: i64,
    pub offline_grace_period_seconds: i64,
    pub warn_seconds: i64,
    pub disable_enforcement: bool,
    pub filter: ProcessFilter,
}

impl Default for Config {
    fn default() -> Self {
        Self {
            sample_interval_seconds: 15,
            grace_period_seconds: 30,
            kill_after_seconds: 10,
            offline_grace_period_seconds: 60,
            warn_seconds: DEFAULT_WARN_SECONDS,
            disable_enforcement: false,
            filter: ProcessFilter::default(),
        }
    }
}

impl Config {
    pub fn doom_settings(&self) -> DoomSettings {
        DoomSettings {
            grace_seconds: self.grace_period_seconds,
            kill_after_seconds: self.kill_after_seconds,
        }
    }

    /// Apply the server's key/value pairs on top of the defaults. Returns one message per
    /// rejected option (CB-009, CB-010); the caller logs them together.
    ///
    /// Numeric options are validated (AHK stored raw strings, section 1.1: "resolve, don't
    /// copy"); an invalid value keeps the default. Unknown keys are ignored (CB-019).
    pub fn apply<'a, I>(&mut self, pairs: I) -> Vec<String>
    where
        I: IntoIterator<Item = (&'a str, &'a str)>,
    {
        let mut errors = Vec::new();
        for (key, value) in pairs {
            if key.starts_with("watch_process") {
                if let Err(msg) = self.filter.add_watch(value) {
                    errors.push(format!(
                        "Ignoring invalid value for option {key}: '{value}' ({msg})"
                    ));
                }
            } else if key.starts_with("ignore_process") {
                self.filter.add_ignore(value);
            } else if let Err(msg) = self.set_scalar(key, value) {
                errors.push(format!(
                    "Ignoring invalid value for option {key}: '{value}' ({msg})"
                ));
            }
        }
        errors
    }

    fn set_scalar(&mut self, key: &str, value: &str) -> Result<(), &'static str> {
        let number = |v: &str| v.trim().parse::<i64>().map_err(|_| "not a number");
        let non_negative = |v: &str| match number(v)? {
            n if n >= 0 => Ok(n),
            _ => Err("must not be negative"),
        };
        match key {
            "sample_interval_seconds" => {
                self.sample_interval_seconds = match number(value)? {
                    n if n > 0 => n,
                    _ => return Err("must be positive"),
                }
            }
            "grace_period_seconds" => self.grace_period_seconds = non_negative(value)?,
            "kill_after_seconds" => self.kill_after_seconds = non_negative(value)?,
            "offline_grace_period_seconds" => {
                self.offline_grace_period_seconds = non_negative(value)?;
            }
            "warn_seconds" => self.warn_seconds = non_negative(value)?,
            "disable_enforcement" => {
                // AHK truthiness: non-empty and not "0" (L302 style).
                let v = value.trim();
                self.disable_enforcement = !v.is_empty() && v != "0";
            }
            _ => {}
        }
        Ok(())
    }
}

/// A window as reported by the adapter, already resolved to its root owner window (CB-024).
/// `process` is the executable name of the *original* window's process.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct RawWindow {
    pub id: u64,
    pub title: String,
    pub process: String,
    /// Full path of the program, when it could be read.
    pub path: Option<String>,
}

/// All windows sharing one title: the unit limits match on; ids are the unit that is closed.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct Window {
    pub title: String,
    pub ids: Vec<u64>,
    /// Process of the first window seen for the title (CB-027).
    pub process: String,
    /// Set for watched, windowless processes (CB-029, CB-031).
    pub pid: Option<u32>,
    /// Program path of the first window seen for the title.
    pub path: Option<String>,
}

/// Ignore set (case-insensitive process names) and watch map (name -> synthetic title).
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct ProcessFilter {
    ignore: BTreeSet<String>,
    watch: BTreeMap<String, String>,
}

impl Default for ProcessFilter {
    fn default() -> Self {
        Self {
            ignore: DEFAULT_IGNORE_PROCESSES
                .iter()
                .map(|n| n.to_lowercase())
                .collect(),
            watch: BTreeMap::new(),
        }
    }
}

impl ProcessFilter {
    /// Add to the ignore set; the defaults cannot be removed (CB-004). Unlike AHK the value is
    /// trimmed, and an empty value is ignored.
    pub fn add_ignore(&mut self, name: &str) {
        let name = name.trim();
        if !name.is_empty() {
            self.ignore.insert(name.to_lowercase());
        }
    }

    /// Parse `name=title`, splitting on the **last** `=`, trimming both sides (CB-006..008).
    pub fn add_watch(&mut self, value: &str) -> Result<(), &'static str> {
        let Some((name, title)) = value.rsplit_once('=') else {
            return Err("expected name=title");
        };
        self.add_watch_pair(name, title)
    }

    /// Add a watched process with an already separated name and title (same validation as
    /// [`add_watch`](Self::add_watch)); used by the JSON config where the two are separate fields.
    pub fn add_watch_pair(&mut self, name: &str, title: &str) -> Result<(), &'static str> {
        let (name, title) = (name.trim(), title.trim());
        if name.is_empty() {
            return Err("empty process name");
        }
        if title.is_empty() {
            return Err("empty title");
        }
        self.watch.insert(name.to_lowercase(), title.to_owned());
        Ok(())
    }

    /// Case-insensitive ignore check (CB-022).
    pub fn is_ignored(&self, process: &str) -> bool {
        self.ignore.contains(&process.to_lowercase())
    }

    /// Watched processes as `(lowercase name, synthetic title)`.
    pub fn watched(&self) -> impl Iterator<Item = (&str, &str)> {
        self.watch.iter().map(|(n, t)| (n.as_str(), t.as_str()))
    }

    /// Build one sample (CB-020..034, CB-037).
    ///
    /// * windows with an empty title or an ignored process are dropped (CB-021, CB-022);
    /// * windows are grouped by title, ids de-duplicated (CB-025, CB-026), process of the first
    ///   window kept (CB-027);
    /// * each running watched process adds or annotates the entry for its synthetic title
    ///   (CB-029..031, CB-033: the ignore set does not apply to watched processes);
    /// * newlines in titles are replaced by a space so they cannot corrupt the `/rx` body
    ///   (CB-037);
    /// * the result is sorted case-insensitively by title, then by code point (CB-034).
    ///
    /// `pid_of` returns the first PID of a running process by (lowercase) name (CB-030, CB-032).
    pub fn build_sample<F>(&self, raw: &[RawWindow], pid_of: F) -> Vec<Window>
    where
        F: Fn(&str) -> Option<u32>,
    {
        let mut by_title: BTreeMap<String, Window> = BTreeMap::new();
        for w in raw {
            let title = sanitize_title(&w.title);
            if title.is_empty() || self.is_ignored(&w.process) {
                continue;
            }
            let entry = by_title.entry(title.clone()).or_insert_with(|| Window {
                title,
                ids: Vec::new(),
                process: w.process.clone(),
                pid: None,
                path: w.path.clone(),
            });
            if !entry.ids.contains(&w.id) {
                entry.ids.push(w.id);
            }
        }
        for (name, title) in self.watched() {
            let Some(pid) = pid_of(name) else { continue };
            let title = sanitize_title(title);
            by_title
                .entry(title.clone())
                .or_insert_with(|| Window {
                    title,
                    ids: Vec::new(),
                    process: name.to_owned(),
                    pid: None,
                    path: None,
                })
                .pid = Some(pid);
        }
        let mut sample: Vec<Window> = by_title.into_values().collect();
        sample.sort_by(|a, b| {
            a.title
                .to_lowercase()
                .cmp(&b.title.to_lowercase())
                .then_with(|| a.title.cmp(&b.title))
        });
        sample
    }
}

fn sanitize_title(title: &str) -> String {
    title.replace(['\r', '\n'], " ").trim().to_owned()
}

#[cfg(test)]
mod tests {
    use super::*;

    fn raw(id: u64, title: &str, process: &str) -> RawWindow {
        RawWindow {
            id,
            title: title.into(),
            process: process.into(),
            path: None,
        }
    }

    fn no_pids(_: &str) -> Option<u32> {
        None
    }

    fn apply(pairs: &[(&str, &str)]) -> (Config, Vec<String>) {
        let mut c = Config::default();
        let errors = c.apply(pairs.iter().copied());
        (c, errors)
    }

    #[test]
    fn cb001_defaults() {
        let c = Config::default();
        assert_eq!(c.sample_interval_seconds, 15);
        assert_eq!(c.grace_period_seconds, 30);
        assert_eq!(c.kill_after_seconds, 10);
        assert_eq!(c.offline_grace_period_seconds, 60);
        assert!(!c.disable_enforcement);
        assert_eq!(c.filter.watched().count(), 0);
        assert_eq!(c.warn_seconds, 300);
    }

    #[test]
    fn cb002_default_ignore_set_is_exact() {
        let f = ProcessFilter::default();
        for n in DEFAULT_IGNORE_PROCESSES {
            assert!(f.is_ignored(n), "{n}");
        }
        assert_eq!(f.ignore.len(), 4);
        assert!(!f.is_ignored("notepad.exe"));
    }

    #[test]
    fn cb003_scalar_override_leaves_other_defaults() {
        let (c, errors) = apply(&[("grace_period_seconds", "45")]);
        assert!(errors.is_empty());
        assert_eq!(c.grace_period_seconds, 45);
        assert_eq!(c.kill_after_seconds, 10);
        assert_eq!(c.doom_settings().grace_seconds, 45);
    }

    #[test]
    fn cb004_ignore_process_adds_to_defaults() {
        let (c, _) = apply(&[("ignore_process", "foo.exe")]);
        assert!(c.filter.is_ignored("foo.exe"));
        assert!(c.filter.is_ignored("explorer.exe"));
    }

    #[test]
    fn cb005_ignore_process_prefix_keys() {
        let (c, _) = apply(&[("ignore_process2", "bar.exe")]);
        assert!(c.filter.is_ignored("bar.exe"));
    }

    #[test]
    fn cb006_watch_process_parses_name_and_title() {
        let (c, errors) = apply(&[("watch_process1", "spotify.exe=Spotify")]);
        assert!(errors.is_empty());
        assert_eq!(
            c.filter.watched().collect::<Vec<_>>(),
            vec![("spotify.exe", "Spotify")]
        );
    }

    #[test]
    fn cb007_watch_process_trims_both_sides() {
        let (c, _) = apply(&[("watch_process", " a.exe = My Title ")]);
        assert_eq!(
            c.filter.watched().collect::<Vec<_>>(),
            vec![("a.exe", "My Title")]
        );
    }

    #[test]
    fn cb008_watch_process_splits_on_last_equals() {
        let (c, _) = apply(&[("watch_process", "a=b=c")]);
        assert_eq!(c.filter.watched().collect::<Vec<_>>(), vec![("a=b", "c")]);
    }

    #[test]
    fn cb009_watch_process_without_equals_is_reported() {
        let (c, errors) = apply(&[("watch_process", "noequals")]);
        assert_eq!(c.filter.watched().count(), 0);
        assert_eq!(errors.len(), 1);
        assert!(
            errors[0].starts_with("Ignoring invalid value for option watch_process: 'noequals'")
        );
    }

    #[test]
    fn cb010_every_invalid_value_gets_one_message() {
        let (_, errors) = apply(&[("watch_process1", "x"), ("watch_process2", "y")]);
        assert_eq!(errors.len(), 2);
    }

    #[test]
    fn cb008_trailing_equals_is_invalid() {
        // AHK required at least one non-"=" character after the last "=".
        let (c, errors) = apply(&[("watch_process", "a.exe=")]);
        assert_eq!(c.filter.watched().count(), 0);
        assert_eq!(errors.len(), 1);
    }

    #[test]
    fn cb019_unknown_key_is_ignored_without_error() {
        let (c, errors) = apply(&[("foo", "bar")]);
        assert!(errors.is_empty());
        assert_eq!(c, Config::default());
    }

    #[test]
    fn cb014_disable_enforcement_truthiness() {
        assert!(apply(&[("disable_enforcement", "1")]).0.disable_enforcement);
        assert!(!apply(&[("disable_enforcement", "0")]).0.disable_enforcement);
        assert!(!apply(&[("disable_enforcement", "")]).0.disable_enforcement);
    }

    #[test]
    fn non_numeric_scalar_keeps_default_and_reports() {
        let (c, errors) = apply(&[("grace_period_seconds", "soon")]);
        assert_eq!(c.grace_period_seconds, 30);
        assert_eq!(errors.len(), 1);
        let (c, errors) = apply(&[("sample_interval_seconds", "0")]);
        assert_eq!(c.sample_interval_seconds, 15);
        assert_eq!(errors.len(), 1);
    }

    #[test]
    fn warn_seconds_is_configurable() {
        assert_eq!(apply(&[("warn_seconds", "120")]).0.warn_seconds, 120);
    }

    #[test]
    fn cb020_single_window() {
        let s = ProcessFilter::default().build_sample(&[raw(1, "Notepad", "notepad.exe")], no_pids);
        assert_eq!(
            s,
            vec![Window {
                title: "Notepad".into(),
                ids: vec![1],
                process: "notepad.exe".into(),
                pid: None,
                path: None,
            }]
        );
    }

    #[test]
    fn cb021_empty_title_excluded() {
        let s = ProcessFilter::default().build_sample(&[raw(1, "", "notepad.exe")], no_pids);
        assert!(s.is_empty());
    }

    #[test]
    fn cb022_ignored_process_excluded_case_insensitively() {
        let s =
            ProcessFilter::default().build_sample(&[raw(1, "Desktop", "Explorer.EXE")], no_pids);
        assert!(s.is_empty());
    }

    #[test]
    fn cb025_same_title_groups_ids() {
        let s = ProcessFilter::default()
            .build_sample(&[raw(1, "Doc", "a.exe"), raw(2, "Doc", "a.exe")], no_pids);
        assert_eq!(s.len(), 1);
        assert_eq!(s[0].ids, vec![1, 2]);
    }

    #[test]
    fn cb026_duplicate_root_ids_are_deduplicated() {
        let s = ProcessFilter::default().build_sample(
            &[raw(7, "Editor", "a.exe"), raw(7, "Editor", "a.exe")],
            no_pids,
        );
        assert_eq!(s[0].ids, vec![7]);
    }

    #[test]
    fn cb027_process_of_first_window_wins() {
        let s = ProcessFilter::default()
            .build_sample(&[raw(1, "Same", "a.exe"), raw(2, "Same", "b.exe")], no_pids);
        assert_eq!(s[0].process, "a.exe");
    }

    fn watching() -> ProcessFilter {
        let mut f = ProcessFilter::default();
        f.add_watch("a.exe=A").unwrap();
        f
    }

    #[test]
    fn cb029_watched_process_adds_windowless_entry() {
        let s = watching().build_sample(&[], |n| (n == "a.exe").then_some(42));
        assert_eq!(
            s,
            vec![Window {
                title: "A".into(),
                ids: vec![],
                process: "a.exe".into(),
                pid: Some(42),
                path: None,
            }]
        );
    }

    #[test]
    fn cb030_watched_process_not_running_adds_nothing() {
        assert!(watching().build_sample(&[], no_pids).is_empty());
    }

    #[test]
    fn cb031_watched_process_annotates_existing_window_entry() {
        let s = watching().build_sample(&[raw(5, "A", "other.exe")], |_| Some(9));
        assert_eq!(s.len(), 1);
        assert_eq!(s[0].ids, vec![5]);
        assert_eq!(s[0].process, "other.exe");
        assert_eq!(s[0].pid, Some(9));
    }

    #[test]
    fn cb033_ignore_does_not_apply_to_watched_processes() {
        let mut f = ProcessFilter::default();
        f.add_watch("explorer.exe=Shell").unwrap();
        let s = f.build_sample(&[], |_| Some(3));
        assert_eq!(s.len(), 1);
        assert_eq!(s[0].pid, Some(3));
    }

    #[test]
    fn cb034_sorted_case_insensitively() {
        let s = ProcessFilter::default().build_sample(
            &[
                raw(1, "b", "x.exe"),
                raw(2, "A", "x.exe"),
                raw(3, "c", "x.exe"),
            ],
            no_pids,
        );
        let titles: Vec<_> = s.iter().map(|w| w.title.as_str()).collect();
        assert_eq!(titles, vec!["A", "b", "c"]);
    }

    #[test]
    fn cb037_newlines_in_titles_are_removed() {
        let s = ProcessFilter::default().build_sample(&[raw(1, "a\nb\r\nc", "x.exe")], no_pids);
        assert_eq!(s[0].title, "a b  c");
    }
}
