//! MSI custom actions of the Wasted Youth Tracker installer (P3-12).
//!
//! The MSI embeds this crate's DLL and calls two exported functions (`wix/main.wxs`):
//!
//! * `WytEnroll`: deferred, near the end of the install. Enrolls the machine with the
//!   `SERVER` and `ENROLL_TOKEN` properties (P3-12.2).
//! * `WytAuthorizeUninstall`: deferred, at the start of a real uninstall. Refuses unless the
//!   server accepts the parent's `UNINSTALL_CODE` (P3-12.3).
//!
//! Both receive their input through the deferred `CustomActionData` property, never on a
//! command line. The properties are listed in `MsiHiddenProperties` so Windows Installer masks
//! them in its own log; this code never writes the token or the code to any log or message.
//! The logic below is platform independent and unit tested; `ca` is the thin Windows glue.

pub mod friendly;

use std::fmt;
use std::path::Path;

use wyt_service::config::ServiceConfig;
use wyt_service::enroll::EnrollToken;
use wyt_service::paths::CONFIG_FILE;
use wyt_service::uninstall::Outcome;

/// Parsed `CustomActionData` of the enroll action: `<server>|<token>`.
pub struct EnrollData {
    pub server: String,
    pub token: EnrollToken,
}

impl fmt::Debug for EnrollData {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("EnrollData")
            .field("server", &self.server)
            .field("token", &"<redacted>")
            .finish()
    }
}

/// Parse `<server>|<token>`. A URL never contains `|`, so the first one separates the two.
/// Errors never contain the input (it may hold the token).
pub fn parse_enroll_data(data: &str) -> Result<EnrollData, String> {
    let (server, token) = data.split_once('|').unwrap_or((data, ""));
    let (server, token) = (server.trim(), token.trim());
    if token.is_empty() {
        return Err("ENROLL_TOKEN is empty".into());
    }
    if server.is_empty() {
        return Err(
            "SERVER is missing: install with SERVER=https://your-server together with ENROLL_TOKEN"
                .into(),
        );
    }
    Ok(EnrollData {
        server: server.to_owned(),
        token: EnrollToken::new(token.to_owned()),
    })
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

/// The enroll action. `enroll` is the real enrollment (`wyt_service::app::run_enroll`), injected
/// so the logic can be tested without a server.
pub fn enroll_action(
    data: &str,
    data_dir: &Path,
    enroll: impl FnOnce(&Path, &str, EnrollToken) -> Result<u64, String>,
) -> Result<Enrolled, String> {
    let parsed = parse_enroll_data(data).map_err(|e| friendly::explain_enroll_error(&e))?;
    // Idempotent: an interrupted or repeated install must not fail because the single-use
    // token was already consumed, and must never replace the key.
    if let Some(id) = ServiceConfig::load(&data_dir.join(CONFIG_FILE))
        .map_err(|e| e.to_string())?
        .and_then(|c| c.device_id)
    {
        return Ok(Enrolled::Already(id));
    }
    enroll(data_dir, &parsed.server, parsed.token)
        .map(Enrolled::New)
        .map_err(|e| friendly::explain_enroll_error(&e))
}

/// The uninstall action: the code is the whole `CustomActionData`. `authorize` is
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
    fn parses_server_and_token() {
        let d = parse_enroll_data(&format!(" https://h.example/wyt |{TOKEN}\n")).unwrap();
        assert_eq!(d.server, "https://h.example/wyt");
        assert!(!format!("{d:?}").contains("SECRET"));
    }

    #[test]
    fn errors_never_echo_the_input() {
        for bad in [
            format!("|{TOKEN}"),
            format!("   |{TOKEN}"),
            "https://h.example|".to_owned(),
            String::new(),
        ] {
            let e = parse_enroll_data(&bad).unwrap_err();
            assert!(!e.contains("SECRET") && !e.contains("h.example"), "{e}");
        }
    }

    #[test]
    fn enrolls_with_server_and_token() {
        let dir = tempfile::tempdir().unwrap();
        let r = enroll_action(&format!("https://h|{TOKEN}"), dir.path(), |d, s, t| {
            assert_eq!((d, s), (dir.path(), "https://h"));
            assert!(!t.is_empty());
            Ok(9)
        });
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
        let r = enroll_action(&format!("https://h|{TOKEN}"), dir.path(), |_, _, _| {
            panic!("must not enroll twice")
        });
        assert_eq!(r, Ok(Enrolled::Already(4)));
    }

    #[test]
    fn enroll_failure_is_passed_on() {
        let dir = tempfile::tempdir().unwrap();
        let r = enroll_action(&format!("https://h|{TOKEN}"), dir.path(), |_, _, _| {
            Err("server answered 403 token_invalid".into())
        });
        let e = r.unwrap_err();
        assert!(e.contains("wrong or was already used"), "{e}");
        assert!(e.contains("403 token_invalid"), "{e}");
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
    fn bad_enroll_data_is_explained_too() {
        let dir = tempfile::tempdir().unwrap();
        let r = enroll_action(&format!("|{TOKEN}"), dir.path(), |_, _, _| panic!("no"));
        let e = r.unwrap_err();
        assert!(
            e.contains("server address is missing") && !e.contains("SECRET"),
            "{e}"
        );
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
