//! Wiring: builds the real (or, off Windows, development) adapters and runs the loop or the
//! enrollment. Shared by `--console` mode and the Windows service entry point.

use std::path::Path;
use std::sync::atomic::AtomicBool;
use std::sync::mpsc::Receiver;
use std::sync::Arc;

use wyt_core::signing::RequestSigner;
use wyt_core::SystemClock;
use wyt_platform::NoAddressBar;

use crate::api::{ApiClient, OsNonce};
use crate::config::ServiceConfig;
use crate::enroll::{enroll, EnrollParams, EnrollToken};
use crate::http::UreqTransport;
use crate::keys::{KeyStore, OsSeed};
use crate::paths::CONFIG_FILE;
use crate::queue::{
    BlobStore, FileBlobStore, OfflineQueue, OsKeyGen, QueueLimits, CACHE_FILE, QUEUE_FILE,
};
use crate::runner::{ChannelSleeper, Runner};
use crate::skew::SkewClock;
use crate::store::FileKeyStore;

/// Key store for this platform: DPAPI (machine scope) in an admin-only directory on Windows;
/// an unprotected file elsewhere, for development only.
pub fn open_key_store(dir: &Path) -> Result<Box<dyn KeyStore>, String> {
    #[cfg(windows)]
    {
        // A dev override (WYT_DATA_DIR) is the developer's own folder: do not lock it down.
        if std::env::var_os(crate::paths::DATA_DIR_ENV).is_none() {
            crate::win_store::restrict_dir_to_admins(dir).map_err(|e| e.to_string())?;
        } else {
            std::fs::create_dir_all(dir).map_err(|e| format!("create {}: {e}", dir.display()))?;
        }
        Ok(Box::new(FileKeyStore::new(
            dir,
            crate::win_store::DpapiProtector,
        )))
    }
    #[cfg(not(windows))]
    {
        std::fs::create_dir_all(dir).map_err(|e| format!("create {}: {e}", dir.display()))?;
        log::warn!("development build: the device key is stored unprotected");
        Ok(Box::new(FileKeyStore::new(
            dir,
            crate::store::PlainProtector,
        )))
    }
}

/// A protected file in the data directory: DPAPI (machine scope) in the admin-only directory on
/// Windows, unprotected elsewhere (development only; the key store warns about it already).
fn blob_store(dir: &Path, file: &str) -> Box<dyn BlobStore> {
    #[cfg(windows)]
    {
        Box::new(FileBlobStore::new(
            dir,
            file,
            crate::win_store::DpapiProtector,
        ))
    }
    #[cfg(not(windows))]
    {
        Box::new(FileBlobStore::new(dir, file, crate::store::PlainProtector))
    }
}

/// The offline queue of unsent samples and the store of the limit cache (P3-10). Call after
/// [`open_key_store`], which creates and locks down the directory.
pub fn open_offline(dir: &Path) -> (OfflineQueue, Box<dyn BlobStore>) {
    let queue = OfflineQueue::open(
        blob_store(dir, QUEUE_FILE),
        Box::new(OsKeyGen),
        QueueLimits::default(),
    );
    (queue, blob_store(dir, CACHE_FILE))
}

fn machine_name() -> Option<String> {
    ["COMPUTERNAME", "HOSTNAME"]
        .iter()
        .find_map(|k| std::env::var(k).ok())
        .filter(|n| !n.is_empty())
        .map(|n| n.chars().take(100).collect())
}

/// `enroll` command: returns the new device id.
pub fn run_enroll(data_dir: &Path, server_url: &str, token: EnrollToken) -> Result<u64, String> {
    let keys = open_key_store(data_dir)?;
    let (origin, _) = ServiceConfig {
        server_url: server_url.to_owned(),
        device_id: None,
        helper_path: None,
    }
    .origin_and_prefix();
    let config_path = data_dir.join(CONFIG_FILE);
    let params = EnrollParams {
        server_url,
        config_path: &config_path,
        device_name: machine_name(),
        client_version: Some(env!("CARGO_PKG_VERSION").to_owned()),
    };
    enroll(
        &params,
        token,
        keys.as_ref(),
        &mut OsSeed,
        UreqTransport::new(&origin),
        SystemClock,
        OsNonce,
    )
    .map_err(|e| e.to_string())
}

/// Uninstall authorization (P3-12.3): the server must accept the parent's code.
pub fn run_authorize_uninstall(
    data_dir: &Path,
    code: &str,
) -> Result<crate::uninstall::Outcome, String> {
    let config = ServiceConfig::load(&data_dir.join(CONFIG_FILE)).map_err(|e| e.to_string())?;
    let Some(config) = config else {
        return Ok(crate::uninstall::Outcome::NotEnrolled);
    };
    let (origin, _) = config.origin_and_prefix();
    let keys = open_key_store(data_dir)?;
    crate::uninstall::authorize(
        data_dir,
        code,
        keys.as_ref(),
        UreqTransport::new(&origin),
        SystemClock,
        OsNonce,
    )
    .map_err(|e| e.to_string())
}

/// Run the sampling loop until `stop` fires (or its sender is dropped).
pub fn run_loop(
    data_dir: &Path,
    stop: Receiver<()>,
    resume: Arc<AtomicBool>,
) -> Result<(), String> {
    let config = ServiceConfig::load(&data_dir.join(CONFIG_FILE))
        .map_err(|e| e.to_string())?
        .ok_or("service.toml not found: run `wyt-service enroll` first")?;
    let device_id = config
        .device_id
        .ok_or("service.toml has no device_id: run `wyt-service enroll` first")?;
    let key = open_key_store(data_dir)?
        .load()
        .map_err(|e| e.to_string())?
        .ok_or("device key not found: enroll again")?;
    let (origin, prefix) = config.origin_and_prefix();
    if origin.starts_with("http://") {
        log::warn!("server_url is plain http: signatures protect integrity but not privacy");
    }

    let (clock, skew) = SkewClock::new(SystemClock);
    let signer = RequestSigner::new(key, clock, OsNonce);
    let api = ApiClient::new(
        UreqTransport::new(&origin),
        signer,
        &prefix,
        Some(device_id),
    )
    .with_skew(skew);

    log::info!(
        "wyt-service {} started, device {device_id}, server {origin}",
        env!("CARGO_PKG_VERSION")
    );
    let debug = crate::paths::disable_enforcement(data_dir);
    if debug {
        log::warn!("debug mode: nothing will be closed or killed (disable-enforcement file)");
    }
    let desktop = platform::desktop();
    #[cfg(windows)]
    if std::env::var_os("WYT_CONSOLE").is_none() {
        return run_with_helpers(api, &desktop, &config, data_dir, stop, resume, debug);
    }
    let accounts = platform::accounts();
    let mut runner = Runner::new(api, SystemClock, &desktop, &NoAddressBar, &accounts)
        .with_disable_enforcement(debug)
        .with_resume_flag(resume)
        .with_local_offset(platform::local_offset());
    let (queue, cache) = open_offline(data_dir);
    runner = runner.with_offline(queue, cache);
    runner.run(&ChannelSleeper(stop));
    log::info!("wyt-service stopped");
    Ok(())
}

#[cfg(windows)]
mod platform {
    use crate::win_account::{ConsoleSessionAccount, ProcessTokenAccount};
    use crate::win_desktop::WinDesktop;

    pub fn desktop() -> WinDesktop {
        WinDesktop::default()
    }

    pub fn local_offset() -> fn(i64) -> i64 {
        crate::win_account::local_utc_offset
    }

    /// `WYT_CONSOLE=1` is set by `--console`: the developer's own account. As a service the
    /// interactive user is read from the console session's token.
    pub fn accounts() -> Box<dyn crate::runner::AccountSource> {
        if std::env::var_os("WYT_CONSOLE").is_some() {
            Box::new(ProcessTokenAccount)
        } else {
            Box::new(ConsoleSessionAccount)
        }
    }
}

#[cfg(not(windows))]
mod platform {
    use wyt_core::protocol::AccountRef;
    use wyt_platform::FakeDesktop;

    use crate::runner::FixedAccount;

    /// Development stand-in: a desktop with one fake window, so `--console` on Linux can talk
    /// to a dev server.
    pub fn desktop() -> FakeDesktop {
        let d = FakeDesktop::new();
        d.add_process(100, "notepad.exe");
        d.add_window(1, "Untitled - Notepad", 100);
        d
    }

    pub fn local_offset() -> fn(i64) -> i64 {
        |_| 0
    }

    pub fn accounts() -> FixedAccount {
        FixedAccount(Some(AccountRef {
            sid: std::env::var("WYT_DEV_SID").unwrap_or_else(|_| "S-1-5-21-0-0-0-1000".into()),
            name: std::env::var("USER").unwrap_or_else(|_| "dev".into()),
        }))
    }
}

/// Service mode on Windows: the account and the dialogs come from per-session helpers, which
/// the service starts itself (P3-8). The account is the one Windows reports for the helper's
/// pipe connection, not anything the helper says.
#[cfg(windows)]
fn run_with_helpers(
    api: ApiClient<UreqTransport, SkewClock<SystemClock>, OsNonce>,
    desktop: &dyn crate::runner::Desktop,
    config: &ServiceConfig,
    data_dir: &Path,
    stop: Receiver<()>,
    resume: Arc<AtomicBool>,
    debug: bool,
) -> Result<(), String> {
    use crate::hub::HelperHub;
    use crate::sessions::SharedSession;
    use crate::win_pipe::WinPipeServer;
    use crate::win_sessions::SpawnerThread;

    let exe = std::env::current_exe().map_err(|e| format!("current exe: {e}"))?;
    let helper = config.helper_path(&exe);
    log::info!("session helper: {}", helper.display());
    let server = WinPipeServer::create(wyt_ipc::PIPE_NAME).map_err(|e| e.to_string())?;
    let active = SharedSession::default();
    let hub = HelperHub::new(server, Box::new(active.clone()));
    let _spawner = SpawnerThread::start(helper, active);
    let filter_state = crate::filter::FilterState::new();
    let mut filter = crate::filter::service::FilterService::start_or_clean(
        Arc::clone(&filter_state),
        Arc::new(crate::win_filter::TcpPeers),
        Arc::new(crate::win_filter::WinBrowserSettings),
        crate::filter::DEFAULT_PORT,
    );
    let mut runner = Runner::new(api, SystemClock, desktop, &NoAddressBar, &hub)
        .with_ui(&hub)
        .with_disable_enforcement(debug)
        .with_resume_flag(resume)
        .with_local_offset(crate::win_account::local_utc_offset);
    if filter.is_some() {
        runner = runner.with_filter(filter_state);
    }
    let (queue, cache) = open_offline(data_dir);
    runner = runner.with_offline(queue, cache);
    runner.run(&ChannelSleeper(stop));
    if let Some(f) = filter.as_mut() {
        f.stop();
    }
    log::info!("wyt-service stopped");
    Ok(())
}
