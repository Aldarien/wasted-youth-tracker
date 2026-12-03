//! Block and allow lists for sites and programs (`access` in `GET /v1/config`, docs/api/v1.md).
//!
//! The server only stores and serves the lists; the client decides, so the rules also hold while
//! the server is unreachable. One window gets one [`Verdict`]:
//!
//! 1. a blocked program or a blocked site -> `Blocked` (blocked beats allowed),
//! 2. an allowed program or an allowed site -> `Allowed` (never closed for a time limit),
//! 3. `only_allowed_apps`: any other program -> `Blocked`,
//! 4. `only_allowed_sites`: a window whose site is KNOWN and not allowed -> `Blocked`
//!    (a browser window whose address could not be read is left alone: no site, no verdict),
//! 5. otherwise `Neutral`: the time limits decide as before.
//!
//! Sites match their subdomains (`youtube.com` covers `m.youtube.com`); a rule with a path
//! (`youtube.com/shorts`) also needs the page path to start with it, on a segment boundary.

use serde::Deserialize;

/// What the lists say about one window.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Verdict {
    /// Close it right away.
    Blocked,
    /// Never close it because of a time limit.
    Allowed,
    /// The lists have no opinion.
    Neutral,
}

/// The lists as served by the server (all entries already normalized, lower case).
#[derive(Debug, Clone, Default, PartialEq, Eq, Deserialize)]
#[serde(default)]
pub struct Access {
    pub block_sites: Vec<String>,
    pub allow_sites: Vec<String>,
    pub block_apps: Vec<String>,
    pub allow_apps: Vec<String>,
    /// Temporary exceptions that are active now: they win over blocks.
    pub except_sites: Vec<String>,
    pub except_apps: Vec<String>,
    pub only_allowed_sites: bool,
    pub only_allowed_apps: bool,
    /// Unix time the first exception ends: the configuration is fetched again then.
    pub expires_at: Option<i64>,
}

impl Access {
    /// True when no list and no switch is set: nothing to evaluate.
    pub fn is_empty(&self) -> bool {
        *self == Access::default()
    }

    /// The verdict for a window of `process` showing `host` (and page `path`, when known).
    pub fn verdict(&self, process: &str, host: Option<&str>, path: Option<&str>) -> Verdict {
        let process = process.trim().to_ascii_lowercase();
        let site = host.and_then(normalize_host);
        let path = path.map(normalize_path);

        let site_in = |list: &[String]| match &site {
            Some(h) => list
                .iter()
                .any(|rule| site_matches(rule, h, path.as_deref())),
            None => false,
        };
        let app_in = |list: &[String]| list.iter().any(|a| a.eq_ignore_ascii_case(&process));

        if app_in(&self.except_apps) || site_in(&self.except_sites) {
            return Verdict::Allowed;
        }
        if app_in(&self.block_apps) || site_in(&self.block_sites) {
            return Verdict::Blocked;
        }
        if app_in(&self.allow_apps) || site_in(&self.allow_sites) {
            return Verdict::Allowed;
        }
        if self.only_allowed_apps {
            return Verdict::Blocked;
        }
        if self.only_allowed_sites && site.is_some() {
            return Verdict::Blocked;
        }
        Verdict::Neutral
    }

    /// The site lists only, for the network filter, which sees hosts and no programs. Like
    /// [`Self::verdict`], except that `only_allowed_sites` is not applied: the filter would also
    /// meet every background connection of the PC (updates, sync), which that switch must not cut.
    pub fn site_verdict(&self, host: &str, path: Option<&str>) -> Verdict {
        let Some(site) = normalize_host(host) else {
            return Verdict::Neutral;
        };
        let path = path.map(normalize_path);
        let hit = |list: &[String]| {
            list.iter()
                .any(|rule| site_matches(rule, &site, path.as_deref()))
        };
        if hit(&self.except_sites) {
            Verdict::Allowed
        } else if hit(&self.block_sites) {
            Verdict::Blocked
        } else if hit(&self.allow_sites) {
            Verdict::Allowed
        } else {
            Verdict::Neutral
        }
    }
}

fn normalize_host(host: &str) -> Option<String> {
    let h = host.trim().trim_end_matches('.').to_ascii_lowercase();
    let h = h.strip_prefix("www.").unwrap_or(&h).to_owned();
    (!h.is_empty()).then_some(h)
}

fn normalize_path(path: &str) -> String {
    let p = path.split(['?', '#']).next().unwrap_or("");
    let p = p.trim_end_matches('/');
    let p = if p.starts_with('/') {
        p.to_owned()
    } else {
        format!("/{p}")
    };
    if p == "/" {
        String::new()
    } else {
        p.to_ascii_lowercase()
    }
}

/// `rule` is `host` or `host/path` (as the server normalizes it).
fn site_matches(rule: &str, host: &str, path: Option<&str>) -> bool {
    let (rule_host, rule_path) = match rule.split_once('/') {
        Some((h, p)) => (h, Some(format!("/{}", p.to_ascii_lowercase()))),
        None => (rule, None),
    };
    let rule_host = rule_host.to_ascii_lowercase();
    let host_ok = host == rule_host || host.ends_with(&format!(".{rule_host}"));
    if !host_ok {
        return false;
    }
    match (rule_path, path) {
        (None, _) => true,
        (Some(_), None) => false, // the page path is not known: a path rule cannot match
        (Some(rule), Some(page)) => {
            page == rule || (page.starts_with(&rule) && page[rule.len()..].starts_with('/'))
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn s(items: &[&str]) -> Vec<String> {
        items.iter().map(|x| x.to_string()).collect()
    }

    fn lists() -> Access {
        Access {
            block_sites: s(&["tiktok.com", "youtube.com/shorts"]),
            allow_sites: s(&["wikipedia.org"]),
            block_apps: s(&["game.exe"]),
            allow_apps: s(&["calc.exe"]),
            ..Access::default()
        }
    }

    #[test]
    fn nothing_listed_means_no_opinion() {
        assert!(Access::default().is_empty());
        assert_eq!(
            Access::default().verdict("chrome.exe", Some("tiktok.com"), None),
            Verdict::Neutral
        );
    }

    #[test]
    fn a_blocked_site_covers_its_subdomains_but_not_look_alikes() {
        let a = lists();
        let v = |h: &str| a.verdict("chrome.exe", Some(h), None);
        assert_eq!(v("tiktok.com"), Verdict::Blocked);
        assert_eq!(v("www.tiktok.com"), Verdict::Blocked);
        assert_eq!(v("m.tiktok.com"), Verdict::Blocked);
        assert_eq!(v("TikTok.COM."), Verdict::Blocked);
        assert_eq!(v("nottiktok.com"), Verdict::Neutral, "not a subdomain");
        assert_eq!(v("tiktok.com.evil.org"), Verdict::Neutral);
    }

    #[test]
    fn the_site_verdict_uses_only_the_site_lists_and_ignores_only_allowed_sites() {
        let mut a = lists();
        a.only_allowed_sites = true;
        a.only_allowed_apps = true;
        assert_eq!(a.site_verdict("www.tiktok.com", None), Verdict::Blocked);
        assert_eq!(a.site_verdict("en.wikipedia.org", None), Verdict::Allowed);
        assert_eq!(a.site_verdict("example.com", None), Verdict::Neutral);
        assert_eq!(a.site_verdict("", None), Verdict::Neutral);
        // A path rule needs the path: a tunnel to youtube.com (no path) is not blocked by it.
        assert_eq!(a.site_verdict("youtube.com", None), Verdict::Neutral);
        assert_eq!(
            a.site_verdict("youtube.com", Some("/shorts/x")),
            Verdict::Blocked
        );
        a.except_sites = s(&["tiktok.com"]);
        assert_eq!(a.site_verdict("tiktok.com", None), Verdict::Allowed);
    }

    #[test]
    fn a_path_rule_needs_the_path_on_a_segment_boundary() {
        let a = lists();
        let v = |p: Option<&str>| a.verdict("msedge.exe", Some("www.youtube.com"), p);
        assert_eq!(v(Some("/shorts")), Verdict::Blocked);
        assert_eq!(v(Some("/shorts/abc123?feature=share")), Verdict::Blocked);
        assert_eq!(v(Some("/Shorts/")), Verdict::Blocked);
        assert_eq!(v(Some("/shortsbutnot")), Verdict::Neutral);
        assert_eq!(v(Some("/watch?v=1")), Verdict::Neutral);
        assert_eq!(v(Some("/")), Verdict::Neutral);
        assert_eq!(
            v(None),
            Verdict::Neutral,
            "unknown path: a path rule cannot match"
        );
    }

    #[test]
    fn programs_match_by_file_name_ignoring_case() {
        let a = lists();
        assert_eq!(a.verdict("GAME.EXE", None, None), Verdict::Blocked);
        assert_eq!(a.verdict("calc.exe", None, None), Verdict::Allowed);
        assert_eq!(a.verdict("notepad.exe", None, None), Verdict::Neutral);
    }

    #[test]
    fn blocked_beats_allowed() {
        let a = Access {
            block_sites: s(&["example.com/ads"]),
            allow_sites: s(&["example.com"]),
            block_apps: s(&["x.exe"]),
            allow_apps: s(&["x.exe"]),
            ..Access::default()
        };
        assert_eq!(
            a.verdict("chrome.exe", Some("example.com"), Some("/ads/1")),
            Verdict::Blocked
        );
        assert_eq!(
            a.verdict("chrome.exe", Some("example.com"), Some("/news")),
            Verdict::Allowed
        );
        assert_eq!(a.verdict("x.exe", None, None), Verdict::Blocked);
    }

    #[test]
    fn a_temporary_exception_wins_over_a_block() {
        let a = Access {
            block_sites: s(&["youtube.com"]),
            block_apps: s(&["game.exe"]),
            except_sites: s(&["youtube.com"]),
            except_apps: s(&["game.exe"]),
            expires_at: Some(100),
            ..Access::default()
        };
        assert_eq!(
            a.verdict("chrome.exe", Some("m.youtube.com"), None),
            Verdict::Allowed
        );
        assert_eq!(a.verdict("game.exe", None, None), Verdict::Allowed);
        assert!(!a.is_empty());
    }

    #[test]
    fn only_allowed_apps_blocks_everything_else() {
        let a = Access {
            only_allowed_apps: true,
            allow_apps: s(&["calc.exe"]),
            ..Access::default()
        };
        assert_eq!(a.verdict("calc.exe", None, None), Verdict::Allowed);
        assert_eq!(a.verdict("notepad.exe", None, None), Verdict::Blocked);
    }

    #[test]
    fn only_allowed_sites_blocks_known_other_sites_only() {
        let a = Access {
            only_allowed_sites: true,
            allow_sites: s(&["wikipedia.org"]),
            ..Access::default()
        };
        assert_eq!(
            a.verdict("chrome.exe", Some("en.wikipedia.org"), None),
            Verdict::Allowed
        );
        assert_eq!(
            a.verdict("chrome.exe", Some("youtube.com"), None),
            Verdict::Blocked
        );
        assert_eq!(
            a.verdict("chrome.exe", None, None),
            Verdict::Neutral,
            "a browser window whose address is unknown is not blocked wholesale"
        );
        assert_eq!(
            a.verdict("notepad.exe", None, None),
            Verdict::Neutral,
            "no site, no site rule"
        );
    }

    #[test]
    fn parses_the_server_json_with_missing_parts() {
        let a: Access =
            serde_json::from_str(r#"{"block_sites":["tiktok.com"],"only_allowed_sites":true}"#)
                .unwrap();
        assert_eq!(a.block_sites, s(&["tiktok.com"]));
        assert!(a.only_allowed_sites && !a.only_allowed_apps && a.allow_apps.is_empty());
        let none: Access = serde_json::from_str("{}").unwrap();
        assert!(none.is_empty());
    }
}
