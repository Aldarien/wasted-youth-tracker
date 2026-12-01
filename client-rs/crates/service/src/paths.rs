//! Where the service keeps its files. Production: `%ProgramData%\WYT\`. For development the
//! `WYT_DATA_DIR` environment variable overrides it on every platform.

use std::ffi::OsString;
use std::path::PathBuf;

pub const DATA_DIR_ENV: &str = "WYT_DATA_DIR";
pub const CONFIG_FILE: &str = "service.toml";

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
