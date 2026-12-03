//! The browser settings that send the browsers through the proxy and keep them from changing it.
//!
//! - Chrome, Edge, Brave and Chromium read machine policies from the registry
//!   (`HKLM\SOFTWARE\Policies\...`); the registry part is in `win_filter`, the names and values are
//!   here.
//! - Firefox and its forks (LibreWolf, Waterfox, ...) read `distribution\policies.json` in their
//!   install folder. The file usually has other policies (LibreWolf ships many), so only the two
//!   entries of ours are set and removed, and the rest is kept.
//!
//! All of it needs administrator rights, which the child's account does not have.

use std::path::{Path, PathBuf};

use serde_json::{json, Map, Value};

/// Registry keys under `HKLM` of the Chromium based browsers.
pub const CHROMIUM_POLICY_KEYS: [&str; 4] = [
    r"SOFTWARE\Policies\Google\Chrome",
    r"SOFTWARE\Policies\Microsoft\Edge",
    r"SOFTWARE\Policies\BraveSoftware\Brave",
    r"SOFTWARE\Policies\Chromium",
];

/// The values set in each of those keys: the proxy, and no DNS over HTTPS (which would resolve
/// names around the filter).
pub fn chromium_values(port: u16) -> [(&'static str, String); 3] {
    [
        ("ProxyMode", "fixed_servers".to_owned()),
        ("ProxyServer", format!("127.0.0.1:{port}")),
        ("DnsOverHttpsMode", "off".to_owned()),
    ]
}

/// Folders (under Program Files) and programs of the Firefox family.
const FIREFOX_FOLDERS: [&str; 8] = [
    "Mozilla Firefox",
    "Firefox Developer Edition",
    "Firefox Nightly",
    "Mozilla Firefox ESR",
    "LibreWolf",
    "Waterfox",
    "Floorp",
    "Mullvad Browser",
];
const FIREFOX_PROGRAMS: [&str; 6] = [
    "firefox.exe",
    "librewolf.exe",
    "waterfox.exe",
    "floorp.exe",
    "mullvadbrowser.exe",
    "zen.exe",
];

/// Install folders of the Firefox family: the usual ones under `program_dirs` and the folders of
/// `known_programs` (full paths to executables, e.g. from the registry), where the program exists.
pub fn firefox_install_dirs(
    program_dirs: &[PathBuf],
    known_programs: &[PathBuf],
    exists: &dyn Fn(&Path) -> bool,
) -> Vec<PathBuf> {
    let mut dirs: Vec<PathBuf> = Vec::new();
    let mut add = |dir: PathBuf| {
        if !dirs.contains(&dir) {
            dirs.push(dir);
        }
    };
    for base in program_dirs {
        for folder in FIREFOX_FOLDERS {
            let dir = base.join(folder);
            if FIREFOX_PROGRAMS.iter().any(|p| exists(&dir.join(p))) {
                add(dir);
            }
        }
    }
    for program in known_programs {
        let is_firefox_family = program
            .file_name()
            .and_then(|n| n.to_str())
            .is_some_and(|n| FIREFOX_PROGRAMS.iter().any(|p| p.eq_ignore_ascii_case(n)));
        if let (true, Some(dir)) = (is_firefox_family && exists(program), program.parent()) {
            add(dir.to_path_buf());
        }
    }
    dirs
}

fn proxy_address(port: u16) -> String {
    format!("127.0.0.1:{port}")
}

/// `policies.json` with the proxy and the DNS settings of ours set; `existing` is the current
/// content (anything else in it is kept).
pub fn firefox_policies_apply(existing: Option<&str>, port: u16) -> Result<String, String> {
    let mut root: Value = match existing.map(str::trim).filter(|t| !t.is_empty()) {
        Some(text) => serde_json::from_str(text).map_err(|e| format!("policies.json: {e}"))?,
        None => json!({}),
    };
    let obj = root
        .as_object_mut()
        .ok_or("policies.json is not a JSON object")?;
    let policies = obj
        .entry("policies")
        .or_insert_with(|| Value::Object(Map::new()))
        .as_object_mut()
        .ok_or("policies.json: \"policies\" is not an object")?;
    let address = proxy_address(port);
    policies.insert(
        "Proxy".into(),
        json!({
            "Mode": "manual",
            "Locked": true,
            "HTTPProxy": address,
            "SSLProxy": address,
            "UseHTTPProxyForAllProtocols": true,
            "Passthrough": "localhost, 127.0.0.1",
        }),
    );
    policies.insert(
        "DNSOverHTTPS".into(),
        json!({ "Enabled": false, "Locked": true }),
    );
    serde_json::to_string_pretty(&root).map_err(|e| e.to_string())
}

/// What `policies.json` becomes without our entries: `Some(text)` to write, `None` when nothing
/// worth keeping is left (the file is then deleted). Entries that are not ours (another proxy
/// set by someone else) are left alone.
pub fn firefox_policies_remove(existing: &str, port: u16) -> Result<Option<String>, String> {
    let mut root: Value =
        serde_json::from_str(existing).map_err(|e| format!("policies.json: {e}"))?;
    let Some(obj) = root.as_object_mut() else {
        return Ok(Some(existing.to_owned()));
    };
    let mut empty = false;
    if let Some(policies) = obj.get_mut("policies").and_then(Value::as_object_mut) {
        let ours = policies
            .get("Proxy")
            .and_then(|p| p.get("HTTPProxy"))
            .and_then(Value::as_str)
            == Some(proxy_address(port).as_str());
        if ours {
            policies.remove("Proxy");
            policies.remove("DNSOverHTTPS");
        }
        empty = policies.is_empty();
    }
    if empty {
        obj.remove("policies");
    }
    // Only comments (keys starting with "__") are left: nothing worth keeping.
    if obj.keys().all(|k| k.starts_with("__")) {
        return Ok(None);
    }
    serde_json::to_string_pretty(&root)
        .map(Some)
        .map_err(|e| e.to_string())
}

fn policies_path(dir: &Path) -> PathBuf {
    dir.join("distribution").join("policies.json")
}

/// Writes the settings into every folder; returns what was done and what failed, one line each.
/// A file that is already right is not touched (the browser's folder is watched by nobody, but a
/// needless write would also change its date).
pub fn apply_firefox(dirs: &[PathBuf], port: u16) -> Vec<String> {
    let mut report = Vec::new();
    for dir in dirs {
        let path = policies_path(dir);
        let existing = std::fs::read_to_string(&path).ok();
        let wanted = match firefox_policies_apply(existing.as_deref(), port) {
            Ok(w) => w,
            Err(e) => {
                report.push(format!("{}: not changed ({e})", path.display()));
                continue;
            }
        };
        if existing.as_deref() == Some(wanted.as_str()) {
            continue;
        }
        let result = std::fs::create_dir_all(path.parent().unwrap_or(dir))
            .and_then(|()| std::fs::write(&path, wanted));
        match result {
            Ok(()) => report.push(format!(
                "{}: proxy and DNS settings written",
                path.display()
            )),
            Err(e) => report.push(format!("{}: could not be written ({e})", path.display())),
        }
    }
    report
}

/// The reverse of [`apply_firefox`].
pub fn remove_firefox(dirs: &[PathBuf], port: u16) -> Vec<String> {
    let mut report = Vec::new();
    for dir in dirs {
        let path = policies_path(dir);
        let Ok(existing) = std::fs::read_to_string(&path) else {
            continue;
        };
        let result = match firefox_policies_remove(&existing, port) {
            Ok(Some(text)) if text != existing => std::fs::write(&path, text),
            Ok(Some(_)) => continue,
            Ok(None) => std::fs::remove_file(&path),
            Err(e) => {
                report.push(format!("{}: not changed ({e})", path.display()));
                continue;
            }
        };
        match result {
            Ok(()) => report.push(format!("{}: our settings removed", path.display())),
            Err(e) => report.push(format!("{}: could not be changed ({e})", path.display())),
        }
    }
    report
}

#[cfg(test)]
mod tests {
    use super::*;

    const LIBREWOLF: &str = r#"{
        "__COMMENT__ More Information": "https://example.org",
        "policies": {
            "DisableTelemetry": true,
            "WebsiteFilter": { "Block": ["https://localhost/*"] }
        }
    }"#;

    #[test]
    fn our_settings_are_added_and_the_rest_is_kept() {
        let out = firefox_policies_apply(Some(LIBREWOLF), 17180).unwrap();
        let v: Value = serde_json::from_str(&out).unwrap();
        assert_eq!(v["policies"]["DisableTelemetry"], true);
        assert_eq!(
            v["policies"]["WebsiteFilter"]["Block"][0],
            "https://localhost/*"
        );
        assert_eq!(v["__COMMENT__ More Information"], "https://example.org");
        assert_eq!(v["policies"]["Proxy"]["Mode"], "manual");
        assert_eq!(v["policies"]["Proxy"]["Locked"], true);
        assert_eq!(v["policies"]["Proxy"]["HTTPProxy"], "127.0.0.1:17180");
        assert_eq!(v["policies"]["Proxy"]["SSLProxy"], "127.0.0.1:17180");
        assert_eq!(v["policies"]["DNSOverHTTPS"]["Enabled"], false);
        assert_eq!(v["policies"]["DNSOverHTTPS"]["Locked"], true);
    }

    #[test]
    fn a_missing_or_empty_file_gets_a_new_one_and_applying_twice_changes_nothing() {
        for existing in [None, Some(""), Some("  \n")] {
            let out = firefox_policies_apply(existing, 1234).unwrap();
            assert_eq!(
                serde_json::from_str::<Value>(&out).unwrap()["policies"]["Proxy"]["HTTPProxy"],
                "127.0.0.1:1234"
            );
        }
        let once = firefox_policies_apply(Some(LIBREWOLF), 17180).unwrap();
        assert_eq!(firefox_policies_apply(Some(&once), 17180).unwrap(), once);
    }

    #[test]
    fn a_file_that_is_not_json_is_refused_not_overwritten() {
        assert!(firefox_policies_apply(Some("{ nope"), 1).is_err());
        assert!(firefox_policies_apply(Some("[1]"), 1).is_err());
        assert!(firefox_policies_apply(Some(r#"{"policies": 3}"#), 1).is_err());
    }

    #[test]
    fn removing_takes_out_only_our_entries() {
        let ours = firefox_policies_apply(Some(LIBREWOLF), 17180).unwrap();
        let back = firefox_policies_remove(&ours, 17180).unwrap().unwrap();
        let v: Value = serde_json::from_str(&back).unwrap();
        assert!(v["policies"].get("Proxy").is_none());
        assert!(v["policies"].get("DNSOverHTTPS").is_none());
        assert_eq!(v["policies"]["DisableTelemetry"], true);
    }

    #[test]
    fn a_file_that_only_held_our_entries_is_deleted_and_a_foreign_proxy_is_left() {
        let ours = firefox_policies_apply(None, 17180).unwrap();
        assert_eq!(firefox_policies_remove(&ours, 17180).unwrap(), None);

        let foreign = r#"{"policies":{"Proxy":{"HTTPProxy":"10.0.0.1:3128","Mode":"manual"}}}"#;
        let kept = firefox_policies_remove(foreign, 17180).unwrap().unwrap();
        assert_eq!(
            serde_json::from_str::<Value>(&kept).unwrap()["policies"]["Proxy"]["HTTPProxy"],
            "10.0.0.1:3128"
        );
    }

    #[test]
    fn install_folders_are_found_by_name_and_by_known_program() {
        let program_files = PathBuf::from("/pf");
        let exists = |p: &Path| {
            [
                "/pf/LibreWolf/librewolf.exe",
                "/pf/Firefox Developer Edition/firefox.exe",
                "/pf/Mozilla Firefox/readme.txt", // no program inside: not an install
                "/elsewhere/Portable/waterfox.exe",
                "/elsewhere/Portable/other.exe",
            ]
            // Windows joins with a backslash.
            .contains(&p.to_str().unwrap().replace('\\', "/").as_str())
        };
        let known = [
            PathBuf::from("/elsewhere/Portable/waterfox.exe"),
            PathBuf::from("/elsewhere/Portable/other.exe"),
            PathBuf::from("/pf/LibreWolf/librewolf.exe"), // already found by name
        ];
        let dirs = firefox_install_dirs(&[program_files], &known, &exists);
        let dirs: Vec<String> = dirs
            .iter()
            .map(|d| d.to_str().unwrap().replace('\\', "/"))
            .collect();
        assert_eq!(
            dirs,
            vec![
                "/pf/Firefox Developer Edition",
                "/pf/LibreWolf",
                "/elsewhere/Portable"
            ]
        );
    }

    #[test]
    fn files_are_written_changed_only_when_needed_and_removed_again() {
        let tmp = tempfile::tempdir().unwrap();
        let dir = tmp.path().join("LibreWolf");
        std::fs::create_dir_all(dir.join("distribution")).unwrap();
        let file = dir.join("distribution").join("policies.json");
        std::fs::write(&file, LIBREWOLF).unwrap();
        let fresh = tmp.path().join("Firefox");
        std::fs::create_dir_all(&fresh).unwrap();
        let dirs = vec![dir, fresh.clone()];

        let first = apply_firefox(&dirs, 17180);
        assert_eq!(first.len(), 2, "{first:?}");
        assert!(std::fs::read_to_string(&file)
            .unwrap()
            .contains("127.0.0.1:17180"));
        assert!(fresh.join("distribution").join("policies.json").is_file());
        assert!(
            apply_firefox(&dirs, 17180).is_empty(),
            "nothing to do the second time"
        );

        let removed = remove_firefox(&dirs, 17180);
        assert_eq!(removed.len(), 2, "{removed:?}");
        let left = std::fs::read_to_string(&file).unwrap();
        assert!(left.contains("DisableTelemetry") && !left.contains("17180"));
        assert!(!fresh.join("distribution").join("policies.json").exists());
    }

    #[test]
    fn the_chromium_values_name_the_proxy_and_switch_dns_over_https_off() {
        let values = chromium_values(17180);
        assert_eq!(values[0], ("ProxyMode", "fixed_servers".to_owned()));
        assert_eq!(values[1], ("ProxyServer", "127.0.0.1:17180".to_owned()));
        assert_eq!(values[2], ("DnsOverHttpsMode", "off".to_owned()));
        assert!(CHROMIUM_POLICY_KEYS
            .iter()
            .any(|k| k.ends_with(r"Google\Chrome")));
        assert!(CHROMIUM_POLICY_KEYS
            .iter()
            .any(|k| k.ends_with(r"Microsoft\Edge")));
    }
}
