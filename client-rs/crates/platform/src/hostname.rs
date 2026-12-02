//! P3-5.5: browser hostname extraction, as pure functions.
//!
//! The AHK client sent titles only; the v1 protocol has an optional `windows[].hostname`.
//! Method (see `README.md` for limits): hostnames come from the browser **address bar text**
//! when a UI source supplies it ([`AddressBarSource`]), otherwise from the window **title**, but
//! a title only yields a host when the page has no title of its own (browsers then show the
//! URL) or the title contains an explicit `http(s)://` URL. Everything else returns `None`:
//! the host of a normally titled page ("YouTube - Mozilla Firefox") is NOT in the title.

/// Browser image names whose window titles end with a product suffix.
const BROWSERS: [&str; 8] = [
    "chrome.exe",
    "msedge.exe",
    "firefox.exe",
    "brave.exe",
    "opera.exe",
    "vivaldi.exe",
    "iexplore.exe",
    "librewolf.exe",
];

/// Title suffixes the browsers append (after a hyphen or dash), longest first.
const SUFFIXES: [&str; 12] = [
    "Mozilla Firefox",
    "Google Chrome",
    "Microsoft\u{200b} Edge",
    "Microsoft Edge",
    "Brave",
    "Opera",
    "Vivaldi",
    "LibreWolf",
    "Internet Explorer",
    "Chromium",
    "Firefox",
    "Chrome",
];

pub fn is_browser_process(image_name: &str) -> bool {
    BROWSERS.iter().any(|b| image_name.eq_ignore_ascii_case(b))
}

/// Source of the address-bar text of a browser window (UI Automation on Windows). Not
/// implemented by this crate yet; see README "Limits".
pub trait AddressBarSource {
    fn address(&self, window_id: u64) -> Option<String>;
}

/// An [`AddressBarSource`] that never knows anything (title-only mode).
#[derive(Debug, Clone, Copy, Default)]
pub struct NoAddressBar;

impl AddressBarSource for NoAddressBar {
    fn address(&self, _window_id: u64) -> Option<String> {
        None
    }
}

/// Remove the trailing browser product suffix (`" - Mozilla Firefox"`, Edge's
/// `" and 3 more pages - Personal - Microsoft Edge"`, em/en dash variants). Returns the page
/// title unchanged when no known suffix is present.
pub fn strip_browser_suffix(title: &str) -> &str {
    let t = title.trim();
    for sep in [" - ", " \u{2013} ", " \u{2014} "] {
        for suffix in SUFFIXES {
            if let Some(rest) = t.strip_suffix(suffix) {
                if let Some(page) = rest.strip_suffix(sep) {
                    return strip_edge_extras(page.trim());
                }
            }
        }
    }
    t
}

/// Edge appends profile and tab-count extras before its suffix:
/// `Page and 3 more pages - Personal`.
fn strip_edge_extras(page: &str) -> &str {
    // "<page> - Personal" / "<page> - Work": profile name, one extra segment.
    // Without a Windows PC to check every profile shape we only trim the tab-count part.
    if let Some(idx) = page.rfind(" and ") {
        let tail = &page[idx + 5..];
        if tail.ends_with(" more pages") || tail.ends_with(" more page") {
            let n = tail.split(' ').next().unwrap_or("");
            if !n.is_empty() && n.chars().all(|c| c.is_ascii_digit()) {
                return page[..idx].trim();
            }
        }
    }
    page
}

/// Hostname of a URL or URL-like address text (`https://User@Example.com:8080/a?b`,
/// `example.com/path`, `localhost:3000`). Lower-cased, port, userinfo and trailing dot removed.
/// Returns `None` for text that is not a plausible host (search phrases, `about:blank`, `file:`).
pub fn host_from_url_text(text: &str) -> Option<String> {
    let t = text.trim();
    if t.is_empty() || t.contains(char::is_whitespace) {
        return None;
    }
    let rest = match t.find("://") {
        Some(i) => {
            let scheme = &t[..i];
            if !matches!(
                scheme.to_ascii_lowercase().as_str(),
                "http" | "https" | "ftp"
            ) {
                return None;
            }
            &t[i + 3..]
        }
        None => t,
    };
    let authority = rest.split(['/', '?', '#']).next().unwrap_or("");
    let authority = authority.rsplit('@').next().unwrap_or(authority);
    let host = if let Some(stripped) = authority.strip_prefix('[') {
        // IPv6 literal: [::1]:8080
        let end = stripped.find(']')?;
        return is_ipv6_literal(&stripped[..end]).then(|| stripped[..end].to_ascii_lowercase());
    } else {
        authority.split(':').next().unwrap_or("")
    };
    let host = host.trim_end_matches('.').to_ascii_lowercase();
    is_hostname(&host).then_some(host)
}

/// The page path of an address-bar text, without query and fragment (`youtube.com/shorts/x?a=1`
/// gives `/shorts/x`). Empty for the front page; `None` when the text is not an address.
pub fn path_from_url_text(text: &str) -> Option<String> {
    host_from_url_text(text)?;
    let t = text.trim();
    let rest = t.find("://").map_or(t, |i| &t[i + 3..]);
    let after_host = rest.find(['/', '?', '#']).map_or("", |i| &rest[i..]);
    let path = after_host.split(['?', '#']).next().unwrap_or("");
    Some(path.to_owned())
}

fn is_ipv6_literal(s: &str) -> bool {
    s.contains(':')
        && s.chars()
            .all(|c| c.is_ascii_hexdigit() || c == ':' || c == '.')
}

fn is_hostname(host: &str) -> bool {
    if host.is_empty() || host.len() > 253 {
        return false;
    }
    if host == "localhost" {
        return true;
    }
    let labels: Vec<&str> = host.split('.').collect();
    if labels.len() < 2 {
        return false;
    }
    let label_ok = |l: &str| {
        !l.is_empty()
            && l.len() <= 63
            && !l.starts_with('-')
            && !l.ends_with('-')
            && l.chars().all(|c| c.is_ascii_alphanumeric() || c == '-')
    };
    if !labels.iter().copied().all(label_ok) {
        return false;
    }
    // The last label is a TLD (alphabetic, >= 2) or the host is an IPv4 address.
    let tld = labels[labels.len() - 1];
    let is_ipv4 = labels.len() == 4 && labels.iter().all(|l| l.parse::<u8>().is_ok());
    is_ipv4 || (tld.len() >= 2 && tld.chars().all(|c| c.is_ascii_alphabetic()))
}

/// Best-effort hostname from a browser window title; `None` unless the title carries a URL.
///
/// Accepted: the page part (suffix stripped) is itself a URL with an explicit scheme or a
/// `host/path` form (browsers show this for pages without a `<title>`), or it contains a token
/// with an explicit `http(s)://` scheme. A bare `Node.js` is not accepted: without a `/` or a
/// scheme a dotted word is indistinguishable from a normal page title.
pub fn host_from_title(title: &str, process: &str) -> Option<String> {
    if !is_browser_process(process) {
        return None;
    }
    let page = strip_browser_suffix(title);
    let looks_like_url = |s: &str| s.contains("://") || (s.contains('/') && !s.starts_with('/'));
    if !page.contains(char::is_whitespace) && looks_like_url(page) {
        return host_from_url_text(page);
    }
    page.split_whitespace()
        .filter(|tok| tok.contains("://"))
        .find_map(host_from_url_text)
}

/// Hostname for one browser window: address bar first (exact), then the title heuristic.
pub fn hostname_for(
    window_id: u64,
    title: &str,
    process: &str,
    bars: &dyn AddressBarSource,
) -> Option<String> {
    if !is_browser_process(process) {
        return None;
    }
    bars.address(window_id)
        .and_then(|a| host_from_url_text(&a))
        .or_else(|| host_from_title(title, process))
}

#[cfg(test)]
mod tests {
    use super::*;

    fn host(s: &str) -> Option<String> {
        host_from_url_text(s)
    }

    #[test]
    fn urls_with_scheme() {
        assert_eq!(
            host("https://www.YouTube.com/watch?v=1"),
            Some("www.youtube.com".into())
        );
        assert_eq!(host("http://example.com"), Some("example.com".into()));
        assert_eq!(
            host("https://user:pw@a.example.org:8443/x#f"),
            Some("a.example.org".into())
        );
        assert_eq!(host("https://example.com./"), Some("example.com".into()));
    }

    #[test]
    fn page_paths_without_query_or_fragment() {
        let p = path_from_url_text;
        assert_eq!(
            p("https://www.youtube.com/shorts/abc?feature=share"),
            Some("/shorts/abc".into())
        );
        assert_eq!(p("youtube.com/shorts"), Some("/shorts".into()));
        assert_eq!(p("https://example.com"), Some(String::new()));
        assert_eq!(p("https://example.com/?q=1"), Some("/".into()));
        assert_eq!(p("example.com#top"), Some(String::new()));
        assert_eq!(p("not an address"), None);
    }

    #[test]
    fn bare_hosts_and_special_hosts() {
        assert_eq!(host("example.com/path"), Some("example.com".into()));
        assert_eq!(host("localhost:3000/app"), Some("localhost".into()));
        assert_eq!(host("http://192.168.1.10:80/"), Some("192.168.1.10".into()));
        assert_eq!(host("http://[::1]:8080/"), Some("::1".into()));
    }

    #[test]
    fn rejects_non_hosts() {
        for s in [
            "",
            "about:blank",
            "file:///C:/x.html",
            "chrome://settings",
            "two words.com",
            "http://",
            "http://-bad-.com/",
            "singlelabel/path",
            "https://exa_mple.com",
            "1.2.3.999",
        ] {
            assert_eq!(host(s), None, "{s}");
        }
    }

    #[test]
    fn strips_suffixes() {
        assert_eq!(strip_browser_suffix("YouTube - Mozilla Firefox"), "YouTube");
        assert_eq!(strip_browser_suffix("Docs - Google Chrome"), "Docs");
        assert_eq!(strip_browser_suffix("A \u{2014} Mozilla Firefox"), "A");
        assert_eq!(strip_browser_suffix("A - B - Brave"), "A - B");
        assert_eq!(strip_browser_suffix("Notepad"), "Notepad");
        assert_eq!(
            strip_browser_suffix("Inbox and 3 more pages - Microsoft Edge"),
            "Inbox"
        );
    }

    #[test]
    fn normal_page_titles_have_no_host() {
        assert_eq!(
            host_from_title("YouTube - Mozilla Firefox", "firefox.exe"),
            None
        );
        assert_eq!(
            host_from_title("Node.js - Google Chrome", "chrome.exe"),
            None
        );
        assert_eq!(host_from_title("Wikipedia", "chrome.exe"), None);
    }

    #[test]
    fn untitled_pages_show_url_in_title() {
        assert_eq!(
            host_from_title("example.com/some/page - Google Chrome", "chrome.exe"),
            Some("example.com".into())
        );
        assert_eq!(
            host_from_title(
                "https://www.reddit.com/r/x - Mozilla Firefox",
                "Firefox.exe"
            ),
            Some("www.reddit.com".into())
        );
    }

    #[test]
    fn explicit_url_token_inside_title() {
        assert_eq!(
            host_from_title(
                "Visit https://news.site.org/a now - Microsoft Edge",
                "msedge.exe"
            ),
            Some("news.site.org".into())
        );
    }

    #[test]
    fn non_browsers_never_yield_hosts() {
        assert_eq!(
            host_from_title("https://example.com - Notepad", "notepad.exe"),
            None
        );
    }

    struct Bar(Option<&'static str>);
    impl AddressBarSource for Bar {
        fn address(&self, _id: u64) -> Option<String> {
            self.0.map(str::to_owned)
        }
    }

    #[test]
    fn address_bar_wins_over_title() {
        let h = hostname_for(
            1,
            "x.org/y - Google Chrome",
            "chrome.exe",
            &Bar(Some("https://a.com/")),
        );
        assert_eq!(h, Some("a.com".into()));
    }

    #[test]
    fn falls_back_to_title_then_none() {
        assert_eq!(
            hostname_for(1, "x.org/y - Google Chrome", "chrome.exe", &Bar(None)),
            Some("x.org".into())
        );
        assert_eq!(
            hostname_for(1, "YouTube - Google Chrome", "chrome.exe", &NoAddressBar),
            None
        );
        assert_eq!(
            hostname_for(1, "a", "notepad.exe", &Bar(Some("https://a.com"))),
            None
        );
    }

    #[test]
    fn unusable_address_bar_text_falls_back() {
        assert_eq!(
            hostname_for(
                1,
                "x.org/y - Google Chrome",
                "chrome.exe",
                &Bar(Some("search words"))
            ),
            Some("x.org".into())
        );
    }
}
