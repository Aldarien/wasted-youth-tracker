//! Parent-friendly checks and messages for the installer dialogs (P3-12 UX).
//!
//! Everything here is platform independent and unit tested. The wizard calls it through the
//! immediate custom actions in `ca.rs` (`WytCheckInput`, `WytCheckCode`) before anything is
//! installed, and the deferred actions use [`explain_enroll_error`] and
//! [`explain_uninstall_error`] to turn the technical reason into plain language.
//!
//! Secrets: no function here puts the token or the uninstall code into a returned message,
//! and the checks never send the token or the code anywhere (the single-use token cannot be
//! tested without using it up, so the wizard only checks its shape and that the server answers).

use wyt_service::config::split_url;
use wyt_service::transport::{HttpRequest, Transport};

/// Shortest enrollment token accepted by the wizard (the server issues 43 characters).
const MIN_TOKEN_LEN: usize = 16;

/// Normalize and check the server address typed by the parent. Returns the address without
/// surrounding blanks and without a trailing slash.
pub fn validate_server(raw: &str) -> Result<String, String> {
    let s = raw.trim();
    if s.is_empty() {
        return Err(
            "Please enter the server address. You can copy it from the \"Add device\" \
                    page of the dashboard (for example https://wyt.example.org)."
                .into(),
        );
    }
    if split_url(s).is_none() {
        let lower = s.to_ascii_lowercase();
        return Err(
            if lower.starts_with("http://") || lower.starts_with("https://") {
                "That server address looks incomplete or has spaces in it. Copy it again from the \
             \"Add device\" page of the dashboard."
            } else {
                "The server address must start with https:// (or http://), for example \
             https://wyt.example.org. Copy it from the \"Add device\" page of the dashboard."
            }
            .into(),
        );
    }
    Ok(s.trim_end_matches('/').to_owned())
}

/// Check the shape of the enrollment token (never its validity: that needs the server and
/// would use the token up).
pub fn validate_token(raw: &str) -> Result<String, String> {
    let t = raw.trim();
    if t.is_empty() {
        return Err(
            "Please enter the enrollment token. In the dashboard press \"Add device\"; \
                    the token is shown once on the next page."
                .into(),
        );
    }
    let lower = t.to_ascii_lowercase();
    if lower.starts_with("http://") || lower.starts_with("https://") {
        return Err(
            "That looks like the server address, not the token. The token is the long \
                    code shown below the address on the \"Add device\" page."
                .into(),
        );
    }
    if t.chars().any(char::is_whitespace) {
        return Err(
            "The token must not contain spaces or line breaks. Copy only the token, \
                    nothing before or after it."
                .into(),
        );
    }
    if t.len() < MIN_TOKEN_LEN
        || !t
            .chars()
            .all(|c| c.is_ascii_alphanumeric() || c == '-' || c == '_')
    {
        return Err(
            "That does not look like a complete enrollment token (it is a long code of \
                    letters and digits). Copy it again from the \"Add device\" page; use the \
                    copy button or select all of it."
                .into(),
        );
    }
    Ok(t.to_owned())
}

/// Ask the server's `/health` whether it is there. Does not send the token.
pub fn check_server_reachable<T: Transport>(server: &str, transport: &mut T) -> Result<(), String> {
    let (_, prefix) = split_url(server).unwrap_or_default();
    let req = HttpRequest {
        method: "GET",
        path: format!("{prefix}/health"),
        headers: Vec::new(),
        body: Vec::new(),
    };
    match transport.send(&req) {
        Err(_) => Err(UNREACHABLE.into()),
        Ok(r) if r.status == 200 && String::from_utf8_lossy(&r.body).contains("ok") => Ok(()),
        Ok(r) if r.status == 404 || r.status == 200 => Err(
            "The address answered, but it does not look like a Wasted Youth Tracker server. \
             Check the address (it may need a path such as /wyt at the end) and copy it again \
             from the \"Add device\" page."
                .into(),
        ),
        Ok(r) => Err(format!(
            "The server answered with an error ({}). Try again in a minute; if it keeps \
             happening, ask whoever runs the server.",
            r.status
        )),
    }
}

const UNREACHABLE: &str = "This PC cannot reach the server. Check that the PC is connected to \
    the internet, that the address is spelled exactly as shown in the dashboard, and open the \
    address in a web browser on this PC to see whether it loads. If a secure address (https://) \
    fails everywhere, check the date and time of this PC.";

/// All checks of the install page, in the order a parent would fix them. `Ok` carries the
/// normalized server address.
pub fn check_install_input<T: Transport>(
    server: &str,
    token: &str,
    transport: impl FnOnce(&str) -> T,
) -> Result<String, String> {
    let server = validate_server(server)?;
    validate_token(token)?;
    let mut t = transport(&server);
    check_server_reachable(&server, &mut t)?;
    Ok(server)
}

/// Check the shape of an uninstall code (`K7QM2-9XWPD`; case, dashes and spaces do not matter).
pub fn validate_uninstall_code(raw: &str) -> Result<(), String> {
    let code: String = raw
        .chars()
        .filter(|c| !c.is_whitespace() && *c != '-')
        .collect();
    if code.is_empty() {
        return Err(
            "Please enter the uninstall code. A parent gets it in the dashboard: open \
                    the devices page and press \"Uninstall code\" next to this PC."
                .into(),
        );
    }
    if code.len() < 6 || !code.chars().all(|c| c.is_ascii_alphanumeric()) {
        return Err(
            "That does not look like an uninstall code (about ten letters and digits, \
                    like K7QM2-9XWPD). Copy it again from the devices page of the dashboard."
                .into(),
        );
    }
    Ok(())
}

/// Plain-language text for a failed enrollment. `raw` is the technical reason from
/// `wyt_service::app::run_enroll`; it is appended for the log, never the token.
pub fn explain_enroll_error(raw: &str) -> String {
    let lead = if raw.contains("token_expired") {
        "This enrollment token has expired (tokens last 24 hours). In the dashboard press \
         \"Add device\" again to get a new one, then run the installer again."
    } else if raw.contains("token_invalid") {
        "This enrollment token is wrong or was already used (each token works only once). In \
         the dashboard press \"Add device\" again to get a new one, then run the installer again."
    } else if raw.contains("timestamp_out_of_window") {
        "The date or time of this PC is wrong, so the server refused it. Fix the date, time and \
         time zone in the Windows settings (turn on \"Set time automatically\"), then run the \
         installer again."
    } else if raw.contains("server unreachable") || raw.contains("cannot be reached") {
        UNREACHABLE
    } else if raw.contains("rate_limited") || raw.contains("answered 429") {
        "The server asked to slow down. Wait a minute and run the installer again."
    } else if raw.contains("unexpected server answer") {
        "The address answered, but not like a Wasted Youth Tracker server. Check the server \
         address and run the installer again."
    } else if raw.contains("SERVER is missing") {
        "The server address is missing. Run the installer again and enter the address from the \
         \"Add device\" page (silent install: SERVER=https://your-server)."
    } else if raw.contains("token is empty") || raw.contains("ENROLL_TOKEN is empty") {
        "The enrollment token is missing. Run the installer again and paste the token from the \
         \"Add device\" page."
    } else {
        "Wasted Youth Tracker could not connect this PC to the server."
    };
    format!("{lead}\n\nNothing was installed. (Technical detail: {raw})")
}

/// Plain-language text for a refused uninstall. Nothing was removed in any of these cases.
pub fn explain_uninstall_error(raw: &str, code_was_empty: bool) -> String {
    if code_was_empty {
        return "Only a parent can remove Wasted Youth Tracker. Get an uninstall code in the \
                dashboard (devices page, button \"Uninstall code\") and enter it when the \
                installer asks, or run: msiexec /x <this msi> UNINSTALL_CODE=<code>. Nothing \
                was removed."
            .into();
    }
    let lead = if raw.contains("uninstall_code_expired") {
        "The uninstall code has expired (it lasts 30 minutes). Press \"Uninstall code\" in the \
         dashboard again and use the new code."
    } else if raw.contains("uninstall_code_invalid") {
        "The uninstall code is wrong or was already used. Five wrong tries cancel a code. Press \
         \"Uninstall code\" in the dashboard again and use the new code."
    } else if raw.contains("timestamp_out_of_window") {
        "The date or time of this PC is wrong, so the server refused the request. Fix the date, \
         time and time zone in the Windows settings and try again."
    } else if raw.contains("server unreachable") || raw.contains("cannot be reached") {
        "This PC cannot reach the server, and only the server can confirm the code. Connect the \
         PC to the internet (a phone hotspot is fine) and try again. A code you already used \
         without success is still valid for 30 minutes."
    } else if raw.contains("device_revoked") || raw.contains("unknown_device") {
        "The server no longer accepts this PC (it was removed or revoked in the dashboard), so \
         it cannot confirm a code. Ask whoever runs the server how to remove the program."
    } else {
        "Wasted Youth Tracker could not confirm the uninstall code with the server."
    };
    format!(
        "{lead}\n\nNothing was removed and the protection keeps running. (Technical detail: {raw})"
    )
}

/// The install/removal runs without an administrator token. The enrollment and the uninstall
/// check run as immediate actions in the user's own context (so that no secret travels in the
/// data of a deferred action, which Windows Installer logs); they need an elevated one.
pub fn not_elevated(removing: bool) -> String {
    let what = if removing { "removed" } else { "installed" };
    let nothing = if removing {
        "Nothing was removed and the protection keeps running."
    } else {
        "Nothing was installed."
    };
    format!(
        "Wasted Youth Tracker must be {what} by a Windows administrator. Right-click the \
         installer and choose \"Run as administrator\" (or start it from an administrator's \
         command prompt) and try again.\n\n{nothing}"
    )
}

/// Text of the last wizard page (the stock `ExitDialog`'s optional text). `server` is the
/// address typed by the parent, empty on an upgrade or reinstall of an enrolled PC.
pub fn finish_text(removing: bool, server: &str) -> String {
    let server = server.trim();
    if removing {
        "Wasted Youth Tracker was removed from this PC. In the dashboard the device now shows \
         as uninstalled; you can delete it there."
            .into()
    } else if server.is_empty() {
        "Wasted Youth Tracker is installed and keeps its connection to the server. Nothing \
         else to do."
            .into()
    } else {
        format!(
            "Next, open the dashboard ({server}). This PC appears under Devices within a \
             minute. Under Unassigned accounts, assign each Windows account to a child, or \
             mark it Parent / untracked."
        )
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn finish_text_says_what_happens_next() {
        let t = finish_text(false, " https://h.example ");
        assert!(t.contains("https://h.example") && t.contains("Unassigned accounts"));
        assert!(finish_text(false, "").contains("Nothing else to do"));
        assert!(finish_text(true, "https://h").contains("uninstalled"));
        assert!(!finish_text(true, "https://h").contains("https://h"));
    }
    use wyt_service::transport::{HttpResponse, ScriptedTransport, TransportError};

    const TOKEN: &str = "abcDEF123456_-ghijKLMNOPqrstuvw012345678";

    #[test]
    fn server_is_normalized_and_checked() {
        assert_eq!(
            validate_server(" https://h.example/wyt/ ").unwrap(),
            "https://h.example/wyt"
        );
        assert!(validate_server("")
            .unwrap_err()
            .contains("enter the server address"));
        assert!(validate_server("wyt.example.org")
            .unwrap_err()
            .contains("https://"));
        assert!(validate_server("https://")
            .unwrap_err()
            .contains("incomplete"));
        assert!(validate_server("https://a b")
            .unwrap_err()
            .contains("incomplete"));
    }

    #[test]
    fn token_shape_errors_are_specific_and_never_echo_the_input() {
        assert_eq!(validate_token(&format!(" {TOKEN}\n")).unwrap(), TOKEN);
        let cases = [
            ("", "enter the enrollment token"),
            ("https://h.example", "server address"),
            ("secret one two", "spaces"),
            ("short-SECRET", "complete enrollment token"),
            ("abcdefghijklmnopqrst!SECRET", "complete enrollment token"),
        ];
        for (input, want) in cases {
            let e = validate_token(input).unwrap_err();
            assert!(e.contains(want), "{input}: {e}");
            assert!(!e.contains("SECRET") && !e.contains("h.example"), "{e}");
        }
    }

    fn health(status: u16, body: &str) -> ScriptedTransport {
        ScriptedTransport::new(vec![Ok(HttpResponse::json(status, body))])
    }

    #[test]
    fn health_ok_uses_the_path_prefix_and_sends_no_secret() {
        let mut t = health(200, r#"{"status":"ok"}"#);
        check_server_reachable("https://h/wyt", &mut t).unwrap();
        assert_eq!(t.requests[0].path, "/wyt/health");
        assert_eq!((t.requests[0].method, t.requests[0].body.len()), ("GET", 0));
    }

    #[test]
    fn unreachable_wrong_site_and_server_errors_have_their_own_text() {
        let mut t = ScriptedTransport::new(vec![Err(TransportError("dns".into()))]);
        assert!(check_server_reachable("https://h", &mut t)
            .unwrap_err()
            .contains("cannot reach the server"));
        assert!(check_server_reachable("https://h", &mut health(404, ""))
            .unwrap_err()
            .contains("does not look like"));
        assert!(
            check_server_reachable("https://h", &mut health(200, "<html>"))
                .unwrap_err()
                .contains("does not look like")
        );
        assert!(check_server_reachable("https://h", &mut health(503, ""))
            .unwrap_err()
            .contains("(503)"));
    }

    #[test]
    fn install_input_checks_in_order_and_returns_the_normalized_server() {
        let ok = check_install_input(" https://h/ ", TOKEN, |s| {
            assert_eq!(s, "https://h");
            health(200, r#"{"status":"ok"}"#)
        });
        assert_eq!(ok.unwrap(), "https://h");
        // A bad server is reported before the token, and the network is not touched.
        let e = check_install_input("nope", "", |_| -> ScriptedTransport {
            panic!("no request")
        })
        .unwrap_err();
        assert!(e.contains("https://"));
        let e = check_install_input("https://h", "", |_| -> ScriptedTransport {
            panic!("no request")
        })
        .unwrap_err();
        assert!(e.contains("enrollment token"));
    }

    #[test]
    fn uninstall_code_shape() {
        validate_uninstall_code(" k7qm2-9xwpd ").unwrap();
        assert!(validate_uninstall_code("  - ")
            .unwrap_err()
            .contains("Uninstall code"));
        assert!(validate_uninstall_code("ab")
            .unwrap_err()
            .contains("does not look like"));
        assert!(validate_uninstall_code("K7QM2-9XW!D")
            .unwrap_err()
            .contains("does not look like"));
    }

    #[test]
    fn enroll_errors_are_explained() {
        let cases = [
            (
                "server answered 403 token_invalid: x",
                "wrong or was already used",
            ),
            ("server answered 403 token_expired: x", "has expired"),
            (
                "server answered 401 timestamp_out_of_window: x",
                "date or time",
            ),
            ("server unreachable: dns", "cannot reach the server"),
            ("server answered 429 rate_limited: x", "slow down"),
            (
                "SERVER is missing: install with ...",
                "server address is missing",
            ),
            ("ENROLL_TOKEN is empty", "token is missing"),
            ("weird", "could not connect"),
        ];
        for (raw, want) in cases {
            let m = explain_enroll_error(raw);
            assert!(m.contains(want), "{raw}: {m}");
            assert!(
                m.contains("Nothing was installed") && m.contains(raw),
                "{m}"
            );
        }
    }

    #[test]
    fn uninstall_errors_are_explained() {
        let cases = [
            (
                "server answered 403 uninstall_code_invalid: x",
                "wrong or was already used",
            ),
            (
                "server answered 403 uninstall_code_expired: x",
                "has expired",
            ),
            (
                "the server cannot be reached (dns); uninstalling needs the server",
                "cannot reach the server",
            ),
            ("server answered 401 device_revoked: x", "no longer accepts"),
            (
                "server answered 401 timestamp_out_of_window: x",
                "date or time",
            ),
            ("weird", "could not confirm"),
        ];
        for (raw, want) in cases {
            let m = explain_uninstall_error(raw, false);
            assert!(
                m.contains(want) && m.contains("Nothing was removed"),
                "{raw}: {m}"
            );
        }
        let m = explain_uninstall_error("no code", true);
        assert!(
            m.contains("UNINSTALL_CODE") && m.contains("Uninstall code"),
            "{m}"
        );
    }

    #[test]
    fn not_elevated_says_what_to_do_and_that_nothing_changed() {
        let i = not_elevated(false);
        assert!(
            i.contains("installed by a Windows administrator")
                && i.contains("Nothing was installed")
        );
        let r = not_elevated(true);
        assert!(
            r.contains("removed by a Windows administrator") && r.contains("Nothing was removed")
        );
    }
}
