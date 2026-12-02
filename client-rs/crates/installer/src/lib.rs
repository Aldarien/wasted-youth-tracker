//! MSI custom actions of the Wasted Youth Tracker installer (P3-12).
//!
//! The MSI embeds this crate's DLL and calls these exported functions (`wix/main.wxs`):
//!
//! * `WytEnroll`: **immediate**, right after `InstallInitialize`. Reads `SERVER` and
//!   `ENROLL_TOKEN` with `MsiGetProperty` and enrolls the machine (P3-12.2).
//! * `WytUndoEnroll`: deferred **rollback**, no data. Removes `device.key` and `service.toml`
//!   when the install fails after `WytEnroll` created them.
//! * `WytAuthorizeUninstall`: **immediate**, right after `InstallInitialize` of a real removal.
//!   Reads `UNINSTALL_CODE` and refuses unless the server accepts it (P3-12.3). It runs before
//!   anything is stopped or deleted, so a refusal changes nothing (fail closed).
//!
//! Why immediate: Windows Installer writes the `CustomActionData` of a deferred action to its
//! log in clear text, whatever `MsiHiddenProperties` says (seen in a real run). A hidden
//! property, in contrast, is masked in the log and can still be read by an immediate action
//! with `MsiGetProperty`. So the token and the code live only in the properties and in this
//! process's memory: no deferred action receives them and nothing is written to a file. This
//! code never writes the token or the code to any log or message.
//! The logic below is platform independent and unit tested; `ca` is the thin Windows glue.

pub mod friendly;

use std::path::Path;

use wyt_service::config::ServiceConfig;
use wyt_service::enroll::EnrollToken;
use wyt_service::paths::CONFIG_FILE;
use wyt_service::store::KEY_FILE;
use wyt_service::uninstall::Outcome;

/// Check the two enrollment inputs. Errors are raw reasons (they go through
/// `friendly::explain_enroll_error`) and never contain the input, which may hold the token.
fn check_enroll_input(server: &str, token: &str) -> Result<(), String> {
    if token.trim().is_empty() {
        return Err("ENROLL_TOKEN is empty".into());
    }
    if server.trim().is_empty() {
        return Err(
            "SERVER is missing: install with SERVER=https://your-server together with ENROLL_TOKEN"
                .into(),
        );
    }
    Ok(())
}

/// What the enroll action did.
#[derive(Debug, PartialEq, Eq)]
pub enum Enrolled {
    /// Newly enrolled as this device.
    New(u64),
    /// `service.toml` already has a device id (reinstall, repair, upgrade): key and id are kept
    /// and the token is not used.
    Already(u64),
}

/// The enroll action. `server` and `token` are the values of the `SERVER` and `ENROLL_TOKEN`
/// properties. `enroll` is the real enrollment (`wyt_service::app::run_enroll`), injected so the
/// logic can be tested without a server.
pub fn enroll_action(
    server: &str,
    token: &str,
    data_dir: &Path,
    enroll: impl FnOnce(&Path, &str, EnrollToken) -> Result<u64, String>,
) -> Result<Enrolled, String> {
    check_enroll_input(server, token).map_err(|e| friendly::explain_enroll_error(&e))?;
    // Idempotent: an interrupted or repeated install must not fail because the single-use
    // token was already consumed, and must never replace the key.
    if let Some(id) = ServiceConfig::load(&data_dir.join(CONFIG_FILE))
        .map_err(|e| e.to_string())?
        .and_then(|c| c.device_id)
    {
        return Ok(Enrolled::Already(id));
    }
    enroll(
        data_dir,
        server.trim(),
        EnrollToken::new(token.trim().to_owned()),
    )
    .map(Enrolled::New)
    .map_err(|e| friendly::explain_enroll_error(&e))
}

/// The rollback of [`enroll_action`] after `Enrolled::New`: delete what the enrollment wrote
/// (`device.key`, `service.toml`) so the PC is not left half enrolled. Missing files are fine.
/// The device stays registered on the server; the parent deletes it there.
pub fn undo_enrollment(data_dir: &Path) -> Result<(), String> {
    for name in [KEY_FILE, CONFIG_FILE] {
        match std::fs::remove_file(data_dir.join(name)) {
            Ok(()) => {}
            Err(e) if e.kind() == std::io::ErrorKind::NotFound => {}
            Err(e) => return Err(format!("could not remove {name}: {e}")),
        }
    }
    Ok(())
}

/// The uninstall action: `code` is the value of the `UNINSTALL_CODE` property. `authorize` is
/// `wyt_service::app::run_authorize_uninstall`, injected for tests.
pub fn uninstall_action(
    code: &str,
    data_dir: &Path,
    authorize: impl FnOnce(&Path, &str) -> Result<Outcome, String>,
) -> Result<Outcome, String> {
    let code = code.trim();
    authorize(data_dir, code).map_err(|e| friendly::explain_uninstall_error(&e, code.is_empty()))
}

#[cfg(windows)]
pub mod ca;

#[cfg(test)]
mod tests {
    use super::*;

    const TOKEN: &str = "tok-SECRET-123";

    #[test]
    fn input_errors_never_echo_the_input() {
        for (server, token) in [
            ("", TOKEN),
            ("   ", TOKEN),
            ("https://h.example", ""),
            ("", ""),
        ] {
            let e = check_enroll_input(server, token).unwrap_err();
            assert!(!e.contains("SECRET") && !e.contains("h.example"), "{e}");
        }
        assert!(check_enroll_input("https://h.example", TOKEN).is_ok());
    }

    #[test]
    fn enrolls_with_the_trimmed_server_and_token() {
        let dir = tempfile::tempdir().unwrap();
        let r = enroll_action(
            " https://h/wyt \n",
            &format!(" {TOKEN}\n"),
            dir.path(),
            |d, s, t| {
                assert_eq!((d, s), (dir.path(), "https://h/wyt"));
                assert!(!t.is_empty());
                assert!(!format!("{t:?}").contains("SECRET"));
                Ok(9)
            },
        );
        assert_eq!(r, Ok(Enrolled::New(9)));
    }

    #[test]
    fn already_enrolled_keeps_key_and_does_not_call_the_server() {
        let dir = tempfile::tempdir().unwrap();
        ServiceConfig {
            server_url: "https://h".into(),
            device_id: Some(4),
            helper_path: None,
        }
        .save(&dir.path().join(CONFIG_FILE))
        .unwrap();
        let r = enroll_action("https://h", TOKEN, dir.path(), |_, _, _| {
            panic!("must not enroll twice")
        });
        assert_eq!(r, Ok(Enrolled::Already(4)));
    }

    #[test]
    fn enroll_failure_is_passed_on() {
        let dir = tempfile::tempdir().unwrap();
        let r = enroll_action("https://h", TOKEN, dir.path(), |_, _, _| {
            Err("server answered 403 token_invalid".into())
        });
        let e = r.unwrap_err();
        assert!(e.contains("wrong or was already used"), "{e}");
        assert!(e.contains("403 token_invalid"), "{e}");
        assert!(!e.contains("SECRET"), "{e}");
    }

    #[test]
    fn bad_enroll_input_is_explained_and_never_reaches_the_server() {
        let dir = tempfile::tempdir().unwrap();
        let r = enroll_action("", TOKEN, dir.path(), |_, _, _| panic!("no"));
        let e = r.unwrap_err();
        assert!(
            e.contains("server address is missing") && !e.contains("SECRET"),
            "{e}"
        );
        let r = enroll_action("https://h", " ", dir.path(), |_, _, _| panic!("no"));
        assert!(r.unwrap_err().contains("token is missing"));
    }

    #[test]
    fn undo_removes_key_and_config_and_nothing_else() {
        let dir = tempfile::tempdir().unwrap();
        for f in [KEY_FILE, CONFIG_FILE, "wyt-service.log"] {
            std::fs::write(dir.path().join(f), "x").unwrap();
        }
        undo_enrollment(dir.path()).unwrap();
        assert!(!dir.path().join(KEY_FILE).exists());
        assert!(!dir.path().join(CONFIG_FILE).exists());
        assert!(dir.path().join("wyt-service.log").exists(), "log is kept");
    }

    #[test]
    fn undo_is_fine_when_nothing_was_written() {
        let dir = tempfile::tempdir().unwrap();
        undo_enrollment(dir.path()).unwrap();
        undo_enrollment(&dir.path().join("missing")).unwrap();
    }

    #[test]
    fn undo_after_a_new_enrollment_leaves_a_clean_retry() {
        // The rollback runs after `Enrolled::New`: a retry must enroll again, not report
        // "already enrolled" from a stale service.toml.
        let dir = tempfile::tempdir().unwrap();
        ServiceConfig {
            server_url: "https://h".into(),
            device_id: Some(9),
            helper_path: None,
        }
        .save(&dir.path().join(CONFIG_FILE))
        .unwrap();
        undo_enrollment(dir.path()).unwrap();
        let r = enroll_action("https://h", TOKEN, dir.path(), |_, _, _| Ok(10));
        assert_eq!(r, Ok(Enrolled::New(10)));
    }

    #[test]
    fn uninstall_without_code_explains_how() {
        let dir = tempfile::tempdir().unwrap();
        let r = uninstall_action("  ", dir.path(), |_, _| Err("no code".into()));
        let e = r.unwrap_err();
        assert!(
            e.contains("UNINSTALL_CODE") && e.contains("Uninstall code"),
            "{e}"
        );
    }

    #[test]
    fn uninstall_refusals_are_explained_in_plain_language() {
        let dir = tempfile::tempdir().unwrap();
        let r = uninstall_action("AB-12", dir.path(), |_, _| {
            Err("server answered 403 uninstall_code_expired: late".into())
        });
        assert!(r.unwrap_err().contains("has expired"));
    }

    #[test]
    fn uninstall_fails_closed_when_the_server_cannot_be_reached() {
        let dir = tempfile::tempdir().unwrap();
        let r = uninstall_action("AB-12", dir.path(), |_, _| {
            Err("server unreachable: connection refused".into())
        });
        assert!(r.is_err(), "an unreachable server must refuse the removal");
    }

    #[test]
    fn uninstall_passes_the_trimmed_code() {
        let dir = tempfile::tempdir().unwrap();
        let r = uninstall_action(" AB-12 ", dir.path(), |_, c| {
            assert_eq!(c, "AB-12");
            Ok(Outcome::Authorized)
        });
        assert_eq!(r, Ok(Outcome::Authorized));
    }

    #[test]
    fn uninstall_on_a_machine_that_never_enrolled_is_allowed() {
        let dir = tempfile::tempdir().unwrap();
        let r = uninstall_action("", dir.path(), |_, _| Ok(Outcome::NotEnrolled));
        assert_eq!(r, Ok(Outcome::NotEnrolled));
    }
}
