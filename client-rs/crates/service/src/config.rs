//! `service.toml`: the only configuration file. It holds the server URL and the device id and
//! deliberately nothing secret (the private key is in `device.key`, the enrollment token is never
//! stored).

use std::fmt;
use std::path::Path;

use serde::{Deserialize, Serialize};

use crate::store::write_atomic;

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct ServiceConfig {
    /// Base URL of the server, e.g. `https://wyt.example.org` or `http://localhost:8080/wyt`.
    pub server_url: String,
    /// Set by enrollment.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub device_id: Option<u64>,
    /// Absolute path of `wyt-helper.exe`, started in every user session (P3-8.5). Default: next
    /// to the service executable. Must be in a directory ordinary users cannot write to.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub helper_path: Option<String>,
}

#[derive(Debug)]
pub struct ConfigError(pub String);

impl fmt::Display for ConfigError {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str(&self.0)
    }
}

impl std::error::Error for ConfigError {}

impl ServiceConfig {
    /// `None` when the file does not exist.
    pub fn load(path: &Path) -> Result<Option<Self>, ConfigError> {
        let text = match std::fs::read_to_string(path) {
            Ok(t) => t,
            Err(e) if e.kind() == std::io::ErrorKind::NotFound => return Ok(None),
            Err(e) => return Err(ConfigError(format!("read {}: {e}", path.display()))),
        };
        let cfg: Self = toml::from_str(&text)
            .map_err(|e| ConfigError(format!("parse {}: {e}", path.display())))?;
        cfg.validate()?;
        Ok(Some(cfg))
    }

    pub fn save(&self, path: &Path) -> Result<(), ConfigError> {
        self.validate()?;
        let text = toml::to_string_pretty(self).map_err(|e| ConfigError(e.to_string()))?;
        write_atomic(path, text.as_bytes()).map_err(|e| ConfigError(e.to_string()))
    }

    pub fn validate(&self) -> Result<(), ConfigError> {
        if split_url(&self.server_url).is_none() {
            return Err(ConfigError(format!(
                "server_url must look like http(s)://host[:port][/prefix], got '{}'",
                self.server_url
            )));
        }
        Ok(())
    }

    /// The helper executable: the configured path, else `wyt-helper.exe` next to `service_exe`.
    pub fn helper_path(&self, service_exe: &Path) -> std::path::PathBuf {
        match &self.helper_path {
            Some(p) => p.into(),
            None => service_exe.with_file_name("wyt-helper.exe"),
        }
    }

    /// `(origin, path prefix)`: `https://h:8443/wyt/` gives `("https://h:8443", "/wyt")`.
    pub fn origin_and_prefix(&self) -> (String, String) {
        split_url(&self.server_url).unwrap_or_default()
    }
}

/// Split a base URL into origin and path prefix without a trailing slash.
pub fn split_url(url: &str) -> Option<(String, String)> {
    let rest = url
        .strip_prefix("https://")
        .or_else(|| url.strip_prefix("http://"))?;
    let scheme_len = url.len() - rest.len();
    let (host, path) = match rest.find('/') {
        Some(i) => rest.split_at(i),
        None => (rest, ""),
    };
    if host.is_empty() || host.contains(char::is_whitespace) || path.contains(['?', '#']) {
        return None;
    }
    Some((
        format!("{}{host}", &url[..scheme_len]),
        path.trim_end_matches('/').to_owned(),
    ))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn split_handles_prefix_and_trailing_slash() {
        assert_eq!(
            split_url("https://h:8443/wyt/"),
            Some(("https://h:8443".into(), "/wyt".into()))
        );
        assert_eq!(
            split_url("http://localhost:8080"),
            Some(("http://localhost:8080".into(), String::new()))
        );
    }

    #[test]
    fn split_rejects_garbage() {
        assert_eq!(split_url("ftp://h"), None);
        assert_eq!(split_url("https://"), None);
        assert_eq!(split_url("https://h/p?q=1"), None);
        assert_eq!(split_url("h.example.org"), None);
    }

    #[test]
    fn helper_path_defaults_next_to_the_service_and_can_be_overridden() {
        let mut c = ServiceConfig {
            server_url: "http://h".into(),
            device_id: None,
            helper_path: None,
        };
        let exe = Path::new("C:/Program Files/WYT/wyt-service.exe");
        assert_eq!(
            c.helper_path(exe),
            Path::new("C:/Program Files/WYT/wyt-helper.exe")
        );
        c.helper_path = Some("D:/x/helper.exe".into());
        assert_eq!(c.helper_path(exe), Path::new("D:/x/helper.exe"));
        let dir = tempfile::tempdir().unwrap();
        let p = dir.path().join("service.toml");
        c.save(&p).unwrap();
        assert_eq!(ServiceConfig::load(&p).unwrap().unwrap(), c);
    }

    #[test]
    fn missing_file_is_none() {
        let dir = tempfile::tempdir().unwrap();
        assert_eq!(
            ServiceConfig::load(&dir.path().join("service.toml")).unwrap(),
            None
        );
    }

    #[test]
    fn roundtrip_with_and_without_device_id() {
        let dir = tempfile::tempdir().unwrap();
        let p = dir.path().join("service.toml");
        let mut c = ServiceConfig {
            server_url: "https://wyt.example.org".into(),
            device_id: None,
            helper_path: None,
        };
        c.save(&p).unwrap();
        assert_eq!(ServiceConfig::load(&p).unwrap().unwrap(), c);
        c.device_id = Some(7);
        c.save(&p).unwrap();
        assert_eq!(ServiceConfig::load(&p).unwrap().unwrap(), c);
    }

    #[test]
    fn unknown_keys_are_rejected_so_secrets_cannot_hide_here() {
        let dir = tempfile::tempdir().unwrap();
        let p = dir.path().join("service.toml");
        std::fs::write(&p, "server_url = \"http://h\"\ntoken = \"x\"\n").unwrap();
        assert!(ServiceConfig::load(&p).is_err());
    }

    #[test]
    fn invalid_url_is_rejected_on_load() {
        let dir = tempfile::tempdir().unwrap();
        let p = dir.path().join("service.toml");
        std::fs::write(&p, "server_url = \"nope\"\n").unwrap();
        assert!(ServiceConfig::load(&p).is_err());
    }
}
