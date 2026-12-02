//! Where the service keeps its files. Production: `%ProgramData%\WYT\`. For development the
//! `WYT_DATA_DIR` environment variable overrides it on every platform.

use std::ffi::OsString;
use std::path::PathBuf;

pub const DATA_DIR_ENV: &str = "WYT_DATA_DIR";
pub const CONFIG_FILE: &str = "service.toml";
/// An empty file with this name in the data directory switches the service to debug mode
/// (`disable_enforcement`, CB-014): nothing is closed or killed, the would-be actions are shown in
/// the helper's debug window (CB-092/093). It lives in the SYSTEM/admin-only data directory, so the
/// child cannot create it and the server cannot send it. Read once at startup; restart to change.
pub const DISABLE_ENFORCEMENT_FILE: &str = "disable-enforcement";

/// Is debug mode on?
pub fn disable_enforcement(data_dir: &std::path::Path) -> bool {
    data_dir.join(DISABLE_ENFORCEMENT_FILE).is_file()
}

/// The data directory (not created here).
pub fn data_dir() -> PathBuf {
    data_dir_from(
        std::env::var_os(DATA_DIR_ENV),
        std::env::var_os("ProgramData"),
    )
}

fn data_dir_from(override_dir: Option<OsString>, program_data: Option<OsString>) -> PathBuf {
    if let Some(d) = override_dir.filter(|d| !d.is_empty()) {
        return PathBuf::from(d);
    }
    let base = program_data
        .filter(|d| !d.is_empty())
        .map_or_else(|| PathBuf::from(r"C:\ProgramData"), PathBuf::from);
    base.join("WYT")
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn debug_mode_is_the_presence_of_the_marker_file() {
        // CB-014
        let dir = tempfile::tempdir().unwrap();
        assert!(!disable_enforcement(dir.path()));
        std::fs::write(dir.path().join(DISABLE_ENFORCEMENT_FILE), "").unwrap();
        assert!(disable_enforcement(dir.path()));
        // A directory of that name is not the flag.
        let dir2 = tempfile::tempdir().unwrap();
        std::fs::create_dir(dir2.path().join(DISABLE_ENFORCEMENT_FILE)).unwrap();
        assert!(!disable_enforcement(dir2.path()));
    }

    #[test]
    fn override_wins() {
        let p = data_dir_from(Some("/tmp/x".into()), Some("/pd".into()));
        assert_eq!(p, PathBuf::from("/tmp/x"));
    }

    #[test]
    fn program_data_gets_wyt_subdir() {
        let p = data_dir_from(None, Some("/pd".into()));
        assert_eq!(p, PathBuf::from("/pd").join("WYT"));
    }

    #[test]
    fn falls_back_to_default_program_data() {
        let p = data_dir_from(Some(OsString::new()), None);
        assert_eq!(p, PathBuf::from(r"C:\ProgramData").join("WYT"));
    }
}
