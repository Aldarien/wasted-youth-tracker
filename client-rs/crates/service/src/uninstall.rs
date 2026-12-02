//! Parent-only uninstall (P3-12.3): the MSI refuses to remove the client unless the server
//! accepts a one-time uninstall code issued in the parent UI (`docs/client-installer.md`).
//!
//! There is deliberately no offline path: a code that could be verified without the server
//! would be a bypass. A machine that cannot reach the server cannot be uninstalled by the code.

use std::fmt;
use std::path::Path;

use wyt_core::signing::{NonceSource, RequestSigner};
use wyt_core::Clock;

use crate::api::{ApiClient, ApiError};
use crate::config::{ConfigError, ServiceConfig};
use crate::keys::{KeyError, KeyStore};
use crate::paths::CONFIG_FILE;
use crate::store::KEY_FILE;
use crate::transport::Transport;

#[derive(Debug, PartialEq, Eq)]
pub enum Outcome {
    /// This machine was never enrolled: nothing to authorize.
    NotEnrolled,
    /// The server accepted the code; the local key and settings were deleted.
    Authorized,
}

#[derive(Debug)]
pub enum UninstallError {
    EmptyCode,
    Config(ConfigError),
    Key(KeyError),
    /// Enrolled but the key is gone: the server cannot be asked; needs a manual cleanup.
    MissingKey,
    Api(ApiError),
}

impl fmt::Display for UninstallError {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            UninstallError::EmptyCode => {
                f.write_str("no uninstall code given (a parent gets one in the web interface)")
            }
            UninstallError::Config(e) => write!(f, "{e}"),
            UninstallError::Key(e) => write!(f, "{e}"),
            UninstallError::MissingKey => f.write_str("the device key is missing"),
            UninstallError::Api(ApiError::Network(e)) => write!(
                f,
                "the server cannot be reached ({e}); uninstalling needs the server to confirm the code"
            ),
            UninstallError::Api(e) => write!(f, "{e}"),
        }
    }
}

impl std::error::Error for UninstallError {}

/// Ask the server to accept `code`; on success delete `device.key` and `service.toml` (the log
/// stays). The code only lives in this call.
pub fn authorize<T: Transport, C: Clock, N: NonceSource>(
    data_dir: &Path,
    code: &str,
    keys: &dyn KeyStore,
    transport: T,
    clock: C,
    nonces: N,
) -> Result<Outcome, UninstallError> {
    let config =
        ServiceConfig::load(&data_dir.join(CONFIG_FILE)).map_err(UninstallError::Config)?;
    let Some((config, device)) = config.and_then(|c| c.device_id.map(|d| (c, d))) else {
        return Ok(Outcome::NotEnrolled);
    };
    let code = code.trim();
    if code.is_empty() {
        return Err(UninstallError::EmptyCode);
    }
    let key = keys
        .load()
        .map_err(UninstallError::Key)?
        .ok_or(UninstallError::MissingKey)?;
    let (_, prefix) = config.origin_and_prefix();
    let mut client = ApiClient::new(
        transport,
        RequestSigner::new(key, clock, nonces),
        &prefix,
        Some(device),
    );
    client.uninstall(code).map_err(UninstallError::Api)?;
    for f in [KEY_FILE, CONFIG_FILE] {
        match std::fs::remove_file(data_dir.join(f)) {
            Ok(()) => {}
            Err(e) if e.kind() == std::io::ErrorKind::NotFound => {}
            Err(e) => {
                return Err(UninstallError::Config(ConfigError(format!(
                    "delete {f}: {e}"
                ))))
            }
        }
    }
    Ok(Outcome::Authorized)
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::keys::{load_or_create, InMemoryKeyStore, SeedSource};
    use crate::transport::{HttpResponse, ScriptedTransport, TransportError};
    use wyt_core::FakeClock;

    struct Seed;
    impl SeedSource for Seed {
        fn seed(&mut self) -> Result<[u8; 32], KeyError> {
            Ok([5; 32])
        }
    }
    struct Nonce;
    impl NonceSource for Nonce {
        fn next_nonce(&mut self) -> Vec<u8> {
            vec![1; 16]
        }
    }

    fn setup(enrolled: bool) -> (tempfile::TempDir, InMemoryKeyStore) {
        let dir = tempfile::tempdir().unwrap();
        let store = InMemoryKeyStore::default();
        if enrolled {
            load_or_create(&store, &mut Seed).unwrap();
            ServiceConfig {
                server_url: "https://h.example/wyt".into(),
                device_id: Some(7),
                helper_path: None,
            }
            .save(&dir.path().join(CONFIG_FILE))
            .unwrap();
            std::fs::write(dir.path().join(KEY_FILE), b"k").unwrap();
        }
        (dir, store)
    }

    fn run(
        dir: &Path,
        store: &InMemoryKeyStore,
        code: &str,
        script: Vec<Result<HttpResponse, TransportError>>,
    ) -> Result<Outcome, UninstallError> {
        authorize(
            dir,
            code,
            store,
            ScriptedTransport::new(script),
            FakeClock::new(1_767_225_600),
            Nonce,
        )
    }

    #[test]
    fn accepted_code_deletes_key_and_settings() {
        let (dir, store) = setup(true);
        let ok = vec![Ok(HttpResponse::json(200, "{}"))];
        let r = run(dir.path(), &store, " ABCD-1234 \n", ok);
        assert_eq!(r.unwrap(), Outcome::Authorized);
        assert!(!dir.path().join(KEY_FILE).exists());
        assert!(!dir.path().join(CONFIG_FILE).exists());
    }

    #[test]
    fn rejected_code_keeps_everything() {
        let (dir, store) = setup(true);
        let body = r#"{"error":{"code":"uninstall_code_invalid","message":"no"}}"#;
        let r = run(
            dir.path(),
            &store,
            "WRONG",
            vec![Ok(HttpResponse::json(403, body))],
        );
        assert_eq!(
            r.unwrap_err().to_string(),
            "server answered 403 uninstall_code_invalid: no"
        );
        assert!(dir.path().join(KEY_FILE).exists());
        assert!(dir.path().join(CONFIG_FILE).exists());
    }

    #[test]
    fn offline_is_refused_with_an_explanation() {
        let (dir, store) = setup(true);
        let script = vec![Err(TransportError("timeout".into()))];
        let r = run(dir.path(), &store, "ABCD", script);
        assert!(r.unwrap_err().to_string().contains("needs the server"));
        assert!(dir.path().join(CONFIG_FILE).exists());
    }

    #[test]
    fn empty_code_is_refused_without_a_request() {
        let (dir, store) = setup(true);
        assert!(matches!(
            run(dir.path(), &store, "  ", vec![]),
            Err(UninstallError::EmptyCode)
        ));
    }

    #[test]
    fn never_enrolled_needs_no_code() {
        let (dir, store) = setup(false);
        let r = run(dir.path(), &store, "", vec![]);
        assert_eq!(r.unwrap(), Outcome::NotEnrolled);
    }

    #[test]
    fn request_is_a_signed_post_with_the_code_only_in_the_body() {
        let key = InMemoryKeyStore::default();
        let (k, _) = load_or_create(&key, &mut Seed).unwrap();
        let t = ScriptedTransport::new(vec![Ok(HttpResponse::json(200, "{}"))]);
        let mut c = ApiClient::new(
            t,
            RequestSigner::new(k, FakeClock::new(1_767_225_600), Nonce),
            "/wyt",
            Some(7),
        );
        c.uninstall("ABCD").unwrap();
        let r = &c.transport().requests[0];
        assert_eq!((r.method, r.path.as_str()), ("POST", "/wyt/v1/uninstall"));
        assert_eq!(r.header("X-WYT-Device"), Some("7"));
        assert!(!r.path.contains("ABCD"));
        assert!(String::from_utf8_lossy(&r.body).contains("ABCD"));
    }
}
