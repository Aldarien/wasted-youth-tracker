//! Setup launcher: one file a parent double-clicks. It runs with an administrator token (the
//! manifest `build.rs` embeds makes Explorer show the UAC prompt), unpacks the MSI it carries into
//! a fresh folder only administrators can change, runs `msiexec /i` on it, waits, removes the
//! folder and returns msiexec's exit code.
//!
//! Why this exists: the MSI's enrollment step runs in the context of the user who started it and
//! needs an elevated token, which "double-click the .msi" does not give (and an .msi has no
//! "Run as administrator" entry). Everything here except the process call is plain std code, so it
//! is tested on any platform.

use std::ffi::OsString;
use std::fs;
use std::io;
use std::path::{Path, PathBuf};

/// The MSI embedded by `build.rs` (`WYT_SETUP_MSI`), or `None` in a build without one.
pub mod payload {
    include!(concat!(env!("OUT_DIR"), "/payload.rs"));
}

/// Properties the launcher passes on. Anything else (for example `TRANSFORMS=`) is refused: the
/// launcher runs elevated and must not become a way to start arbitrary installer operations.
const PROPERTIES: [&str; 3] = ["SERVER", "ENROLL_TOKEN", "UNINSTALL_CODE"];
/// Switches that only change how the installer looks or logs.
const SWITCHES: [&str; 6] = [
    "/qn",
    "/qb",
    "/passive",
    "/quiet",
    "/norestart",
    "/forcerestart",
];

/// Checks the command line of the launcher and returns the arguments for msiexec (after `/i <msi>`).
pub fn allowed_args(args: &[String]) -> Result<Vec<String>, String> {
    let mut out = Vec::new();
    let mut i = 0;
    while i < args.len() {
        let a = &args[i];
        let lower = a.to_ascii_lowercase();
        if SWITCHES.contains(&lower.as_str()) {
            out.push(a.clone());
        } else if lower == "/l*v" {
            let path = args
                .get(i + 1)
                .filter(|p| {
                    !p.starts_with('/') && !p.contains('"') && !p.contains('=') && !p.is_empty()
                })
                .ok_or("/l*v needs a log file name")?;
            out.push(a.clone());
            out.push(path.clone());
            i += 1;
        } else if let Some((name, value)) = a.split_once('=') {
            if !PROPERTIES.contains(&name) {
                return Err(format!(
                    "the setting {name} is not accepted by this installer"
                ));
            }
            if value.is_empty() || value.chars().any(|c| c == '"' || c.is_control()) {
                return Err(format!(
                    "the value of {name} is empty or contains a character that is not allowed"
                ));
            }
            out.push(a.clone());
        } else {
            return Err(format!("the option {a} is not accepted by this installer"));
        }
        i += 1;
    }
    Ok(out)
}

/// True when the command line asks for no windows at all (then errors are not shown in a box:
/// the exit code is the answer, a box would stop a script).
pub fn is_silent(args: &[String]) -> bool {
    args.iter()
        .any(|a| matches!(a.to_ascii_lowercase().as_str(), "/qn" | "/quiet"))
}

/// Arguments of the msiexec call.
pub fn msiexec_args(msi: &Path, extra: &[String]) -> Vec<OsString> {
    let mut v: Vec<OsString> = vec!["/i".into(), msi.as_os_str().to_owned()];
    v.extend(extra.iter().map(OsString::from));
    v
}

/// Folder name that is unique per run.
pub fn run_folder_name(pid: u32, nanos: u128) -> String {
    format!("wyt-setup-{pid}-{nanos:x}")
}

/// Unpacks `msi` into a new folder below `base` (it must not exist yet: `create_dir`, never a
/// folder somebody else prepared), runs `run(msi_path)` and removes the folder again.
pub fn run_with_msi(
    msi: &[u8],
    base: &Path,
    folder_name: &str,
    run: impl FnOnce(&Path) -> io::Result<i32>,
) -> Result<i32, String> {
    let dir = base.join(folder_name);
    fs::create_dir(&dir).map_err(|e| format!("cannot create {}: {e}", dir.display()))?;
    let path: PathBuf = dir.join("wasted-youth-tracker.msi");
    let result = fs::write(&path, msi)
        .map_err(|e| format!("cannot unpack the installer into {}: {e}", dir.display()))
        .and_then(|()| run(&path).map_err(|e| format!("cannot start the Windows installer: {e}")));
    let _ = fs::remove_dir_all(&dir);
    result
}

/// Text for the messages shown to a parent (plain language, no jargon).
pub fn explain(code: i32) -> Option<String> {
    match code {
        0 | 3010 => None,
        1602 => Some("The installation was cancelled.".into()),
        1603 => Some(
            "The installation did not finish and nothing was changed. The message in the installer window says why."
                .into(),
        ),
        1618 => Some("Another installation is running. Wait until it ends, then start this again.".into()),
        other => Some(format!("The installation did not finish (Windows installer code {other}).")),
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn v(items: &[&str]) -> Vec<String> {
        items.iter().map(|s| s.to_string()).collect()
    }

    #[test]
    fn no_arguments_mean_the_normal_wizard() {
        assert_eq!(allowed_args(&[]).unwrap(), Vec::<String>::new());
    }

    #[test]
    fn silent_enrollment_arguments_pass_through() {
        let args = v(&[
            "/qn",
            "SERVER=https://wyt.example.org",
            "ENROLL_TOKEN=abc-_123",
        ]);
        assert_eq!(allowed_args(&args).unwrap(), args);
        assert!(is_silent(&args));
        assert!(!is_silent(&v(&["SERVER=https://x"])));
    }

    #[test]
    fn a_log_file_needs_its_name() {
        assert_eq!(
            allowed_args(&v(&["/l*v", "C:\\Temp\\wyt.log"])).unwrap(),
            v(&["/l*v", "C:\\Temp\\wyt.log"])
        );
        assert!(allowed_args(&v(&["/l*v"])).is_err());
        assert!(allowed_args(&v(&["/l*v", "/qn"])).is_err());
    }

    #[test]
    fn other_installer_operations_and_properties_are_refused() {
        for bad in [
            vec!["/x"],
            vec!["/a"],
            vec!["TRANSFORMS=evil.mst"],
            vec!["REMOVE=ALL"],
            vec!["/i", "other.msi"],
            vec!["ENROLL_TOKEN="],
            vec!["SERVER=a\"b"],
            vec!["whatever"],
        ] {
            assert!(allowed_args(&v(&bad)).is_err(), "{bad:?} must be refused");
        }
    }

    #[test]
    fn msiexec_gets_install_the_file_and_the_arguments() {
        let args = msiexec_args(Path::new("C:\\p\\a.msi"), &v(&["/qn"]));
        assert_eq!(
            args,
            vec![
                OsString::from("/i"),
                OsString::from("C:\\p\\a.msi"),
                OsString::from("/qn")
            ]
        );
    }

    #[test]
    fn the_msi_is_unpacked_run_and_removed() {
        let base = tempfile::tempdir().unwrap();
        let mut seen = None;
        let code = run_with_msi(b"MSI-BYTES", base.path(), "wyt-setup-1", |p| {
            seen = Some((p.to_path_buf(), fs::read(p).unwrap()));
            Ok(0)
        })
        .unwrap();
        assert_eq!(code, 0);
        let (path, content) = seen.unwrap();
        assert_eq!(content, b"MSI-BYTES");
        assert_eq!(path.file_name().unwrap(), "wasted-youth-tracker.msi");
        assert!(
            !base.path().join("wyt-setup-1").exists(),
            "the unpacked folder is removed"
        );
    }

    #[test]
    fn the_exit_code_comes_back_and_the_folder_is_removed_even_on_failure() {
        let base = tempfile::tempdir().unwrap();
        assert_eq!(
            run_with_msi(b"x", base.path(), "a", |_| Ok(1603)).unwrap(),
            1603
        );
        assert!(!base.path().join("a").exists());
        let err = run_with_msi(b"x", base.path(), "b", |_| {
            Err(io::Error::from(io::ErrorKind::NotFound))
        })
        .unwrap_err();
        assert!(err.contains("cannot start the Windows installer"), "{err}");
        assert!(!base.path().join("b").exists());
    }

    #[test]
    fn an_existing_folder_is_never_reused() {
        let base = tempfile::tempdir().unwrap();
        fs::create_dir(base.path().join("taken")).unwrap();
        fs::write(base.path().join("taken").join("planted.txt"), "x").unwrap();
        assert!(run_with_msi(b"x", base.path(), "taken", |_| Ok(0)).is_err());
        assert!(
            base.path().join("taken").join("planted.txt").exists(),
            "what was there is left alone"
        );
    }

    #[test]
    fn folder_names_differ_per_run() {
        assert_ne!(run_folder_name(1, 1), run_folder_name(1, 2));
        assert!(run_folder_name(7, 255).starts_with("wyt-setup-7-ff"));
    }

    #[test]
    fn success_codes_need_no_message_and_failures_are_explained() {
        assert!(explain(0).is_none() && explain(3010).is_none());
        assert!(explain(1602).unwrap().contains("cancelled"));
        assert!(explain(1603).unwrap().contains("nothing was changed"));
        assert!(explain(1618).unwrap().contains("Another installation"));
        assert!(explain(1620).unwrap().contains("1620"));
    }
}
