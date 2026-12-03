//! Self-update (`docs/api/v1.md` section 4.6): a parent approves a version in the console, the
//! server puts an [`ClientUpdate`] offer in a `/v1/rx` answer, and the service downloads the MSI
//! over the same TLS connection, checks size and SHA-256 and hands it to Windows Installer.
//!
//! Trust: the offer and the file are not signed by a release key, so TLS to the configured server
//! is what vouches for them. That is why nothing is installed over plain http (see `app`).
//!
//! The install replaces and restarts this service. An attempt is written down before it starts,
//! so an installer that keeps failing is tried a few times, hours apart, and then left alone.

use std::fs;
use std::path::{Path, PathBuf};
use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::Arc;

use serde::{Deserialize, Serialize};
use sha2::{Digest as _, Sha256};
use wyt_core::protocol::ClientUpdate;

/// Folder inside the data directory (SYSTEM and administrators only).
pub const UPDATE_DIR: &str = "update";
const STATE_FILE: &str = "state.json";
/// Where Windows Installer writes what it did.
pub const INSTALL_LOG: &str = "install.log";
/// Far above any real installer; refuses an endless download.
pub const MAX_PACKAGE_BYTES: u64 = 64 * 1024 * 1024;
pub const MAX_ATTEMPTS: u32 = 3;
pub const RETRY_AFTER_SECONDS: i64 = 6 * 3600;

/// Fetches the approved installer.
pub trait PackageSource: Send {
    fn download(&mut self) -> Result<Vec<u8>, String>;
}

/// Starts the installer. On success it normally ends this process before returning.
pub trait Installer: Send {
    fn install(&mut self, msi: &Path, log: &Path) -> Result<(), String>;
}

/// What the loop does with an offer.
pub trait UpdateSink {
    fn offer(&self, offer: &ClientUpdate, now: i64);
}

#[derive(Debug, Default, Serialize, Deserialize)]
struct State {
    version: String,
    attempts: u32,
    last_attempt: i64,
}

/// `a.b.c` as numbers; anything else (a path, a suffix) is not a version.
fn version_parts(v: &str) -> Option<[u32; 3]> {
    let mut parts = v.split('.');
    let mut out = [0u32; 3];
    for slot in &mut out {
        let p = parts.next()?;
        if p.is_empty() || p.len() > 5 || !p.bytes().all(|b| b.is_ascii_digit()) {
            return None;
        }
        *slot = p.parse().ok()?;
    }
    parts.next().is_none().then_some(out)
}

/// Only forward: Windows Installer refuses a downgrade anyway.
pub fn is_newer(offered: &str, current: &str) -> bool {
    matches!(
        (version_parts(offered), version_parts(current)),
        (Some(o), Some(c)) if o > c
    )
}

fn verify(offer: &ClientUpdate, bytes: &[u8]) -> Result<(), String> {
    if bytes.len() as u64 != offer.size {
        return Err(format!(
            "the download has {} bytes, expected {}",
            bytes.len(),
            offer.size
        ));
    }
    let digest: String = Sha256::digest(bytes)
        .iter()
        .map(|b| format!("{b:02x}"))
        .collect();
    if !digest.eq_ignore_ascii_case(&offer.sha256) {
        return Err("the download does not match its SHA-256".into());
    }
    Ok(())
}

fn load_state(dir: &Path) -> State {
    fs::read(dir.join(STATE_FILE))
        .ok()
        .and_then(|b| serde_json::from_slice(&b).ok())
        .unwrap_or_default()
}

/// Is it time to try this offer? `current` is the running version.
pub fn is_due(dir: &Path, offer: &ClientUpdate, current: &str, now: i64) -> bool {
    if !is_newer(&offer.version, current) || offer.size == 0 || offer.size > MAX_PACKAGE_BYTES {
        return false;
    }
    let state = load_state(dir);
    state.version != offer.version
        || (state.attempts < MAX_ATTEMPTS && now - state.last_attempt >= RETRY_AFTER_SECONDS)
}

/// Download, check and install one offer. Call only when [`is_due`].
pub fn run(
    dir: &Path,
    offer: &ClientUpdate,
    now: i64,
    source: &mut dyn PackageSource,
    installer: &mut dyn Installer,
) -> Result<(), String> {
    fs::create_dir_all(dir).map_err(|e| format!("create {}: {e}", dir.display()))?;
    let previous = load_state(dir);
    let attempts = if previous.version == offer.version {
        previous.attempts
    } else {
        0
    };
    // Written first: a failure below counts too, so a bad offer is not fetched every 15 s.
    let state = State {
        version: offer.version.clone(),
        attempts: attempts + 1,
        last_attempt: now,
    };
    let json = serde_json::to_vec(&state).map_err(|e| e.to_string())?;
    fs::write(dir.join(STATE_FILE), json).map_err(|e| format!("write the update state: {e}"))?;

    let bytes = source.download()?;
    verify(offer, &bytes)?;
    // The version was checked to be digits and dots, so it cannot leave the folder.
    let msi: PathBuf = dir.join(format!("wasted-youth-tracker-{}.msi", offer.version));
    fs::write(&msi, bytes).map_err(|e| format!("write {}: {e}", msi.display()))?;
    installer.install(&msi, &dir.join(INSTALL_LOG))
}

/// Runs updates on their own thread so tracking and limits go on during the download.
pub struct Updater {
    dir: PathBuf,
    current: String,
    busy: Arc<AtomicBool>,
    #[allow(clippy::type_complexity)]
    make: Box<dyn Fn() -> Result<(Box<dyn PackageSource>, Box<dyn Installer>), String>>,
}

impl std::fmt::Debug for Updater {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.debug_struct("Updater")
            .field("dir", &self.dir)
            .field("current", &self.current)
            .finish_non_exhaustive()
    }
}

impl Updater {
    pub fn new(
        data_dir: &Path,
        current: &str,
        make: impl Fn() -> Result<(Box<dyn PackageSource>, Box<dyn Installer>), String> + 'static,
    ) -> Self {
        Self {
            dir: data_dir.join(UPDATE_DIR),
            current: current.to_owned(),
            busy: Arc::new(AtomicBool::new(false)),
            make: Box::new(make),
        }
    }
}

impl UpdateSink for Updater {
    fn offer(&self, offer: &ClientUpdate, now: i64) {
        if !is_due(&self.dir, offer, &self.current, now) || self.busy.swap(true, Ordering::SeqCst) {
            return;
        }
        let (mut source, mut installer) = match (self.make)() {
            Ok(parts) => parts,
            Err(e) => {
                log::warn!("cannot prepare the update: {e}");
                self.busy.store(false, Ordering::SeqCst);
                return;
            }
        };
        log::info!("updating to {} (approved by a parent)", offer.version);
        let (dir, offer, busy) = (self.dir.clone(), offer.clone(), Arc::clone(&self.busy));
        std::thread::spawn(move || {
            match run(&dir, &offer, now, source.as_mut(), installer.as_mut()) {
                Ok(()) => log::info!("the installer of {} finished", offer.version),
                Err(e) => log::warn!("update to {} failed: {e}", offer.version),
            }
            busy.store(false, Ordering::SeqCst);
        });
    }
}

/// `msiexec /i <msi> /qn /norestart /l*v <log>`, from the system folder.
#[cfg(windows)]
#[derive(Debug, Default)]
pub struct MsiExec;

#[cfg(windows)]
impl Installer for MsiExec {
    fn install(&mut self, msi: &Path, log: &Path) -> Result<(), String> {
        use std::os::windows::process::CommandExt as _;
        /// Not tied to this process's console or Ctrl events: it must outlive the service.
        const CREATE_NEW_PROCESS_GROUP: u32 = 0x0000_0200;
        const DETACHED_PROCESS: u32 = 0x0000_0008;
        /// Windows Installer: done, a restart would finish replacing files in use.
        const REBOOT_REQUIRED: i32 = 3010;

        let root = std::env::var_os("SystemRoot").unwrap_or_else(|| r"C:\Windows".into());
        let exe = PathBuf::from(root).join("System32").join("msiexec.exe");
        let status = std::process::Command::new(exe)
            .arg("/i")
            .arg(msi)
            .args(["/qn", "/norestart", "/l*v"])
            .arg(log)
            .creation_flags(CREATE_NEW_PROCESS_GROUP | DETACHED_PROCESS)
            .status()
            .map_err(|e| format!("start msiexec: {e}"))?;
        match status.code() {
            Some(0 | REBOOT_REQUIRED) => Ok(()),
            code => Err(format!(
                "msiexec ended with {code:?}, see {}",
                log.display()
            )),
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    struct Bytes(Vec<u8>);
    impl PackageSource for Bytes {
        fn download(&mut self) -> Result<Vec<u8>, String> {
            Ok(self.0.clone())
        }
    }

    #[derive(Default)]
    struct Recorder(Vec<PathBuf>);
    impl Installer for Recorder {
        fn install(&mut self, msi: &Path, _log: &Path) -> Result<(), String> {
            self.0.push(msi.to_owned());
            Ok(())
        }
    }

    fn offer(version: &str, content: &[u8]) -> ClientUpdate {
        ClientUpdate {
            version: version.into(),
            size: content.len() as u64,
            sha256: Sha256::digest(content)
                .iter()
                .map(|b| format!("{b:02x}"))
                .collect(),
        }
    }

    #[test]
    fn only_a_higher_plain_version_counts() {
        assert!(is_newer("0.1.17", "0.1.16"));
        assert!(is_newer("0.2.0", "0.1.99"));
        for no in ["0.1.16", "0.1.9", "..\\evil", "1.2", "1.2.3.4", "1.2.x", ""] {
            assert!(!is_newer(no, "0.1.16"), "{no}");
        }
    }

    #[test]
    fn a_matching_download_is_written_and_installed() {
        let dir = tempfile::tempdir().unwrap();
        let offer = offer("0.2.0", b"msi bytes");
        let mut installer = Recorder::default();
        assert!(is_due(dir.path(), &offer, "0.1.16", 1000));

        run(
            dir.path(),
            &offer,
            1000,
            &mut Bytes(b"msi bytes".to_vec()),
            &mut installer,
        )
        .unwrap();

        assert_eq!(installer.0.len(), 1);
        assert_eq!(fs::read(&installer.0[0]).unwrap(), b"msi bytes");
    }

    #[test]
    fn a_wrong_download_is_never_installed() {
        let dir = tempfile::tempdir().unwrap();
        let offer = offer("0.2.0", b"msi bytes");
        let mut installer = Recorder::default();
        for wrong in [&b"msi bytez"[..], b"short"] {
            let result = run(
                dir.path(),
                &offer,
                1000,
                &mut Bytes(wrong.to_vec()),
                &mut installer,
            );
            assert!(result.is_err());
        }
        assert!(installer.0.is_empty());
    }

    #[test]
    fn a_failing_version_is_retried_later_and_only_a_few_times() {
        let dir = tempfile::tempdir().unwrap();
        let first = offer("0.2.0", b"msi bytes");
        let mut now = 1000;
        for _ in 0..MAX_ATTEMPTS {
            assert!(is_due(dir.path(), &first, "0.1.16", now));
            let _ = run(
                dir.path(),
                &first,
                now,
                &mut Bytes(Vec::new()),
                &mut Recorder::default(),
            );
            assert!(!is_due(dir.path(), &first, "0.1.16", now + 60), "too soon");
            now += RETRY_AFTER_SECONDS;
        }
        assert!(!is_due(dir.path(), &first, "0.1.16", now), "given up");
        // The next release starts afresh.
        assert!(is_due(dir.path(), &offer("0.2.1", b"x"), "0.1.16", now));
    }

    #[test]
    fn an_oversized_or_empty_offer_is_ignored() {
        let dir = tempfile::tempdir().unwrap();
        let mut o = offer("0.2.0", b"x");
        o.size = MAX_PACKAGE_BYTES + 1;
        assert!(!is_due(dir.path(), &o, "0.1.16", 0));
        o.size = 0;
        assert!(!is_due(dir.path(), &o, "0.1.16", 0));
    }
}
