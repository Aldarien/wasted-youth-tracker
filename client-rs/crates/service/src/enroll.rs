//! Enrollment (P3-7.3): generate or reuse the device key, send token + public key to
//! `/v1/enroll`, persist the device id in `service.toml`.
//!
//! The token only ever lives in an [`EnrollToken`] (redacted `Debug`, no `Display`, no
//! `Clone`) for the duration of the call; it is never logged and never written to disk.

use std::fmt;
use std::path::Path;

use wyt_core::signing::NonceSource;
use wyt_core::signing::RequestSigner;
use wyt_core::Clock;

use crate::api::{ApiClient, ApiError};
use crate::config::{ConfigError, ServiceConfig};
use crate::keys::{generate, KeyError, KeyStore, SeedSource};
use crate::transport::Transport;

/// Single-use enrollment secret.
pub struct EnrollToken(String);

impl EnrollToken {
    pub fn new(token: String) -> Self {
        Self(token.trim().to_owned())
    }

    pub fn is_empty(&self) -> bool {
        self.0.is_empty()
    }

    pub(crate) fn expose(&self) -> &str {
        &self.0
    }
}

impl fmt::Debug for EnrollToken {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str("EnrollToken(<redacted>)")
    }
}

#[derive(Debug)]
pub enum EnrollError {
    /// `service.toml` already has a device id; refuse to enroll twice.
    AlreadyEnrolled(u64),
    EmptyToken,
    Key(KeyError),
    Config(ConfigError),
    Api(ApiError),
}

impl fmt::Display for EnrollError {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            EnrollError::AlreadyEnrolled(id) => {
                write!(f, "this machine is already enrolled as device {id}")
            }
            EnrollError::EmptyToken => f.write_str("the enrollment token is empty"),
            EnrollError::Key(e) => write!(f, "{e}"),
            EnrollError::Config(e) => write!(f, "{e}"),
            EnrollError::Api(e) => write!(f, "{e}"),
        }
    }
}

impl std::error::Error for EnrollError {}

/// What enrollment needs from its environment.
#[derive(Debug)]
pub struct EnrollParams<'a> {
    pub server_url: &'a str,
    pub config_path: &'a Path,
    pub device_name: Option<String>,
    pub client_version: Option<String>,
}

/// Enroll this machine. On success `service.toml` holds the server URL and the device id and
/// the returned id is the device id; the token has been consumed.
pub fn enroll<T: Transport, C: Clock, N: NonceSource>(
    params: &EnrollParams<'_>,
    token: EnrollToken,
    keys: &dyn KeyStore,
    seeds: &mut dyn SeedSource,
    transport: T,
    clock: C,
    nonces: N,
) -> Result<u64, EnrollError> {
    if token.is_empty() {
        return Err(EnrollError::EmptyToken);
    }
    let candidate = ServiceConfig {
        server_url: params.server_url.to_owned(),
        device_id: None,
        helper_path: None,
    };
    let (_, prefix) = candidate.origin_and_prefix();
    candidate.validate().map_err(EnrollError::Config)?;
    if let Some(existing) = ServiceConfig::load(params.config_path).map_err(EnrollError::Config)? {
        if let Some(id) = existing.device_id {
            return Err(EnrollError::AlreadyEnrolled(id));
        }
    }

    // A key that exists is reused. A new one lives in memory until the server has accepted the
    // token: a refused or unreachable enrollment must leave no `device.key` behind.
    let (key, is_new) = match keys.load().map_err(EnrollError::Key)? {
        Some(key) => (key, false),
        None => (generate(seeds).map_err(EnrollError::Key)?, true),
    };
    let signer = RequestSigner::new(key.clone(), clock, nonces);
    let mut client = ApiClient::new(transport, signer, &prefix, None);
    let resp = client
        .enroll(
            &token,
            params.device_name.clone(),
            params.client_version.clone(),
        )
        .map_err(EnrollError::Api)?;
    drop(token);
    if is_new {
        keys.save(&key).map_err(EnrollError::Key)?;
    }

    ServiceConfig {
        server_url: params.server_url.to_owned(),
        device_id: Some(resp.device_id),
        helper_path: None,
    }
    .save(params.config_path)
    .map_err(EnrollError::Config)?;
    Ok(resp.device_id)
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::keys::InMemoryKeyStore;
    use crate::transport::{HttpResponse, ScriptedTransport, TransportError};
    use ed25519_dalek::{Signature, Verifier};
    use wyt_core::signing::canonical_string;
    use wyt_core::FakeClock;

    struct Seed(u8);
    impl SeedSource for Seed {
        fn seed(&mut self) -> Result<[u8; 32], KeyError> {
            Ok([self.0; 32])
        }
    }

    struct Nonce;
    impl NonceSource for Nonce {
        fn next_nonce(&mut self) -> Vec<u8> {
            vec![9; 16]
        }
    }

    const OK: &str = r#"{"device_id":7,"server_time":1767225600}"#;
    const TOKEN: &str = "tok-SECRET-123";

    fn run(
        dir: &Path,
        url: &str,
        transport: ScriptedTransport,
        store: &InMemoryKeyStore,
    ) -> (Result<u64, EnrollError>, ScriptedTransport) {
        // The transport is moved in; use a shared recorder by round-tripping through a cell.
        use std::cell::RefCell;
        use std::rc::Rc;
        struct Shared(Rc<RefCell<ScriptedTransport>>);
        impl Transport for Shared {
            fn send(
                &mut self,
                r: &crate::transport::HttpRequest,
            ) -> Result<HttpResponse, TransportError> {
                self.0.borrow_mut().send(r)
            }
        }
        let cell = Rc::new(RefCell::new(transport));
        let path = dir.join("service.toml");
        let params = EnrollParams {
            server_url: url,
            config_path: &path,
            device_name: Some("KEVIN-PC".into()),
            client_version: Some("0.1.0".into()),
        };
        let r = enroll(
            &params,
            EnrollToken::new(format!("  {TOKEN}\n")),
            store,
            &mut Seed(3),
            Shared(Rc::clone(&cell)),
            FakeClock::new(1_767_225_600),
            Nonce,
        );
        let t = Rc::try_unwrap(cell).unwrap().into_inner();
        (r, t)
    }

    #[test]
    fn success_persists_device_id_and_signs_with_the_new_key() {
        let dir = tempfile::tempdir().unwrap();
        let store = InMemoryKeyStore::default();
        let t = ScriptedTransport::new(vec![Ok(HttpResponse::json(201, OK))]);
        let (r, t) = run(dir.path(), "https://h.example/wyt/", t, &store);
        assert_eq!(r.unwrap(), 7);

        let cfg = ServiceConfig::load(&dir.path().join("service.toml"))
            .unwrap()
            .unwrap();
        assert_eq!(cfg.device_id, Some(7));
        assert_eq!(cfg.server_url, "https://h.example/wyt/");

        let req = &t.requests[0];
        assert_eq!(req.method, "POST");
        assert_eq!(req.path, "/wyt/v1/enroll");
        assert!(req.header("X-WYT-Device").is_none());
        let body: serde_json::Value = serde_json::from_slice(&req.body).unwrap();
        assert_eq!(body["token"], TOKEN); // trimmed
        assert_eq!(body["device_name"], "KEVIN-PC");

        // Proof of possession: the signature verifies under the public key in the body.
        let key = store.load().unwrap().unwrap();
        let canon = canonical_string(
            "POST",
            &req.path,
            req.header("X-WYT-Timestamp").unwrap(),
            req.header("X-WYT-Nonce").unwrap(),
            &req.body,
        );
        use base64::engine::general_purpose::URL_SAFE_NO_PAD;
        use base64::Engine;
        let sig = URL_SAFE_NO_PAD
            .decode(req.header("X-WYT-Signature").unwrap())
            .unwrap();
        let sig = Signature::from_slice(&sig).unwrap();
        key.verifying_key().verify(canon.as_bytes(), &sig).unwrap();
        assert_eq!(
            body["public_key"],
            wyt_core::signing::encode_public_key(&key)
        );
    }

    #[test]
    fn token_is_not_in_the_config_file() {
        let dir = tempfile::tempdir().unwrap();
        let t = ScriptedTransport::new(vec![Ok(HttpResponse::json(201, OK))]);
        run(
            dir.path(),
            "https://h.example",
            t,
            &InMemoryKeyStore::default(),
        )
        .0
        .unwrap();
        for entry in std::fs::read_dir(dir.path()).unwrap() {
            let text = std::fs::read_to_string(entry.unwrap().path()).unwrap();
            assert!(!text.contains("SECRET"), "token leaked to disk");
        }
    }

    #[test]
    fn rejected_token_leaves_no_device_id_and_no_token_in_the_error() {
        let dir = tempfile::tempdir().unwrap();
        let t = ScriptedTransport::new(vec![Ok(HttpResponse::json(
            403,
            r#"{"error":{"code":"token_invalid","message":"Unknown or used token."}}"#,
        ))]);
        let (r, _) = run(
            dir.path(),
            "https://h.example",
            t,
            &InMemoryKeyStore::default(),
        );
        let e = r.unwrap_err();
        assert!(matches!(&e, EnrollError::Api(a) if a.code() == Some("token_invalid")));
        assert!(!format!("{e} {e:?}").contains("SECRET"));
        assert!(!dir.path().join("service.toml").exists());
    }

    #[test]
    fn rejected_token_writes_no_key() {
        let dir = tempfile::tempdir().unwrap();
        let store = InMemoryKeyStore::default();
        let t = ScriptedTransport::new(vec![Ok(HttpResponse::json(
            403,
            r#"{"error":{"code":"token_invalid","message":"Unknown or used token."}}"#,
        ))]);
        let (r, _) = run(dir.path(), "https://h.example", t, &store);
        assert!(r.is_err());
        assert!(store.load().unwrap().is_none(), "a key was stored");
    }

    #[test]
    fn network_failure_writes_no_key_and_a_retry_works() {
        let dir = tempfile::tempdir().unwrap();
        let store = InMemoryKeyStore::default();
        let (r, _) = run(
            dir.path(),
            "https://h.example",
            ScriptedTransport::default(),
            &store,
        );
        assert!(matches!(r, Err(EnrollError::Api(ApiError::Network(_)))));
        assert!(store.load().unwrap().is_none());
        let t = ScriptedTransport::new(vec![Ok(HttpResponse::json(201, OK))]);
        let (r, _) = run(dir.path(), "https://h.example", t, &store);
        assert_eq!(r.unwrap(), 7);
        assert!(store.load().unwrap().is_some());
    }

    #[test]
    fn an_existing_key_is_reused_and_survives_a_rejection() {
        let dir = tempfile::tempdir().unwrap();
        let store = InMemoryKeyStore::default();
        store.save(&generate(&mut Seed(5)).unwrap()).unwrap();
        let before = store.load().unwrap().unwrap().to_bytes();
        let t = ScriptedTransport::new(vec![Ok(HttpResponse::json(
            403,
            r#"{"error":{"code":"token_invalid","message":"x"}}"#,
        ))]);
        let (r, _) = run(dir.path(), "https://h.example", t, &store);
        assert!(r.is_err());
        assert_eq!(store.load().unwrap().unwrap().to_bytes(), before);
    }

    #[test]
    fn already_enrolled_is_refused_before_any_request() {
        let dir = tempfile::tempdir().unwrap();
        ServiceConfig {
            server_url: "https://h.example".into(),
            device_id: Some(4),
            helper_path: None,
        }
        .save(&dir.path().join("service.toml"))
        .unwrap();
        let (r, t) = run(
            dir.path(),
            "https://h.example",
            ScriptedTransport::default(),
            &InMemoryKeyStore::default(),
        );
        assert!(matches!(r, Err(EnrollError::AlreadyEnrolled(4))));
        assert!(t.requests.is_empty());
    }

    #[test]
    fn empty_token_and_bad_url_are_rejected_locally() {
        let dir = tempfile::tempdir().unwrap();
        let path = dir.path().join("service.toml");
        let params = EnrollParams {
            server_url: "nonsense",
            config_path: &path,
            device_name: None,
            client_version: None,
        };
        let r = enroll(
            &params,
            EnrollToken::new("  ".into()),
            &InMemoryKeyStore::default(),
            &mut Seed(1),
            ScriptedTransport::default(),
            FakeClock::new(0),
            Nonce,
        );
        assert!(matches!(r, Err(EnrollError::EmptyToken)));
        let r = enroll(
            &params,
            EnrollToken::new("x".into()),
            &InMemoryKeyStore::default(),
            &mut Seed(1),
            ScriptedTransport::default(),
            FakeClock::new(0),
            Nonce,
        );
        assert!(matches!(r, Err(EnrollError::Config(_))));
    }

    #[test]
    fn token_debug_is_redacted() {
        assert!(!format!("{:?}", EnrollToken::new("abc".into())).contains("abc"));
    }
}
