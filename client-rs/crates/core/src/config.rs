//! Merge of the server's `/v1/config` over the built-in defaults (P3-3.3).
//!
//! Validation lives in [`Config::apply`] / [`ProcessFilter`](crate::filter::ProcessFilter); this
//! module only maps the JSON shape onto them, so the rules (CB-009, CB-010: an invalid value keeps
//! the default and is reported) stay in one place.

use crate::filter::Config;
use crate::protocol::ConfigResponse;

impl Config {
    /// Defaults overlaid with the server config. Returns the config plus one message per rejected
    /// value, for the caller to log.
    ///
    /// * absent settings keep the defaults (the server may send only configured keys);
    /// * `ignore_processes` are added to the built-in ignore set, which cannot be shrunk (CB-004);
    /// * `watch_processes` are added as watch entries.
    pub fn from_server(resp: &ConfigResponse) -> (Config, Vec<String>) {
        let mut config = Config::default();
        let errors = config.apply_server(resp);
        (config, errors)
    }

    /// Overlay the server config on `self` (see [`from_server`](Self::from_server)).
    pub fn apply_server(&mut self, resp: &ConfigResponse) -> Vec<String> {
        let s = &resp.settings;
        let numbers = [
            ("sample_interval_seconds", s.sample_interval_seconds),
            ("grace_period_seconds", s.grace_period_seconds),
            ("kill_after_seconds", s.kill_after_seconds),
            (
                "offline_grace_period_seconds",
                s.offline_grace_period_seconds,
            ),
            ("warn_seconds", s.warn_seconds),
        ];
        let pairs: Vec<(&str, String)> = numbers
            .into_iter()
            .filter_map(|(k, v)| v.map(|v| (k, v.to_string())))
            .collect();
        let mut errors = self.apply(pairs.iter().map(|(k, v)| (*k, v.as_str())));
        for name in &resp.ignore_processes {
            self.filter.add_ignore(name);
        }
        for w in &resp.watch_processes {
            if let Err(msg) = self.filter.add_watch_pair(&w.process, &w.title) {
                errors.push(format!(
                    "Ignoring invalid value for option watch_processes: '{}' / '{}' ({msg})",
                    w.process, w.title
                ));
            }
        }
        errors
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn resp(json: &str) -> ConfigResponse {
        serde_json::from_str(json).unwrap()
    }

    #[test]
    fn spec_sample_equals_defaults_plus_server_lists() {
        let (c, errors) = Config::from_server(&resp(
            r#"{"server_time":1,"account":{"status":"mapped"},
                "settings":{"sample_interval_seconds":15,"grace_period_seconds":30,
                  "kill_after_seconds":10,"offline_grace_period_seconds":60,"warn_seconds":300},
                "ignore_processes":["explorer.exe","LogiOverlay.exe"],
                "watch_processes":[{"process":"spotify.exe","title":"Spotify (no window)"}]}"#,
        ));
        assert!(errors.is_empty());
        assert_eq!(c.sample_interval_seconds, 15);
        assert_eq!(c.warn_seconds, 300);
        assert!(c.filter.is_ignored("EXPLORER.EXE"));
        assert_eq!(
            c.filter.watched().collect::<Vec<_>>(),
            [("spotify.exe", "Spotify (no window)")]
        );
    }

    #[test]
    fn empty_settings_keep_defaults() {
        let (c, errors) = Config::from_server(&resp(
            r#"{"server_time":1,"account":{"status":"unassigned"}}"#,
        ));
        assert!(errors.is_empty());
        assert_eq!(c, Config::default());
    }

    #[test]
    fn server_values_override_defaults_individually() {
        let (c, errors) = Config::from_server(&resp(
            r#"{"server_time":1,"account":{"status":"mapped"},
                "settings":{"warn_seconds":120,"kill_after_seconds":0}}"#,
        ));
        assert!(errors.is_empty());
        assert_eq!(c.warn_seconds, 120);
        assert_eq!(c.kill_after_seconds, 0);
        assert_eq!(c.grace_period_seconds, 30);
        assert_eq!(c.doom_settings().kill_after_seconds, 0);
    }

    #[test]
    fn invalid_values_keep_defaults_and_report() {
        let (c, errors) = Config::from_server(&resp(
            r#"{"server_time":1,"account":{"status":"mapped"},
                "settings":{"sample_interval_seconds":0,"warn_seconds":-5,"grace_period_seconds":45},
                "watch_processes":[{"process":"","title":"x"},{"process":"a.exe","title":" "}]}"#,
        ));
        assert_eq!(errors.len(), 4);
        assert_eq!(c.sample_interval_seconds, 15);
        assert_eq!(c.warn_seconds, 300);
        assert_eq!(c.grace_period_seconds, 45);
        assert_eq!(c.filter.watched().count(), 0);
    }

    #[test]
    fn builtin_ignore_set_cannot_be_removed_by_server() {
        let (c, _) = Config::from_server(&resp(
            r#"{"server_time":1,"account":{"status":"mapped"},"ignore_processes":["x.exe"]}"#,
        ));
        assert!(c.filter.is_ignored("explorer.exe"));
        assert!(c.filter.is_ignored("X.EXE"));
    }

    #[test]
    fn later_config_overlays_earlier_one() {
        let mut c = Config::default();
        c.apply_server(&resp(
            r#"{"server_time":1,"account":{"status":"mapped"},"settings":{"warn_seconds":100}}"#,
        ));
        c.apply_server(&resp(
            r#"{"server_time":2,"account":{"status":"mapped"},"settings":{"grace_period_seconds":5}}"#,
        ));
        assert_eq!((c.warn_seconds, c.grace_period_seconds), (100, 5));
    }
}
