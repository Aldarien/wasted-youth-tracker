//! Runs the proxy together with the browser settings that point at it.
//!
//! The rules that keep the PC usable:
//! - the settings are written only once the proxy is listening, and are taken away when it cannot
//!   start (a browser told to use a proxy that is not there loads nothing);
//! - they are written again every minute, so a browser update that restores its own files, or a
//!   browser installed later, is configured too;
//! - a normal stop takes them away, so removing the program leaves the browsers as they were.
//!   If the service is killed they stay, which is the safe side: no unfiltered browsing.

use std::io;
use std::sync::mpsc::{channel, RecvTimeoutError, Sender};
use std::sync::Arc;
use std::thread::JoinHandle;
use std::time::Duration;

use super::proxy::Proxy;
use super::{BrowserSettings, FilterState, PeerResolver};

/// How often the browser settings are checked and written again.
pub const REAPPLY_EVERY: Duration = Duration::from_secs(60);

#[derive(Debug)]
pub struct FilterService {
    proxy: Proxy,
    settings: Arc<dyn BrowserSettings>,
    port: u16,
    stop_tx: Option<Sender<()>>,
    thread: Option<JoinHandle<()>>,
}

impl std::fmt::Debug for dyn BrowserSettings {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.write_str("BrowserSettings")
    }
}

fn log_lines(lines: Vec<String>) {
    for line in lines {
        log::info!("site filter: {line}");
    }
}

impl FilterService {
    /// Starts the proxy on `port` (0: any free port, for tests) and then the browser settings.
    pub fn start(
        state: Arc<FilterState>,
        peers: Arc<dyn PeerResolver>,
        settings: Arc<dyn BrowserSettings>,
        port: u16,
        reapply_every: Duration,
    ) -> io::Result<Self> {
        let proxy = Proxy::start(state, peers, port)?;
        let port = proxy.addr().port();
        log::info!("site filter: proxy listening on 127.0.0.1:{port}");
        let (stop_tx, stop_rx) = channel::<()>();
        let worker = settings.clone();
        let thread = std::thread::Builder::new()
            .name("wyt-filter-settings".into())
            .spawn(move || loop {
                log_lines(worker.apply(port));
                match stop_rx.recv_timeout(reapply_every) {
                    Err(RecvTimeoutError::Timeout) => {}
                    Ok(()) | Err(RecvTimeoutError::Disconnected) => break,
                }
            })?;
        Ok(Self {
            proxy,
            settings,
            port,
            stop_tx: Some(stop_tx),
            thread: Some(thread),
        })
    }

    /// Like [`Self::start`], but a proxy that cannot start is logged and the settings of an
    /// earlier run are taken away, so the browsers are not left pointing at nothing.
    pub fn start_or_clean(
        state: Arc<FilterState>,
        peers: Arc<dyn PeerResolver>,
        settings: Arc<dyn BrowserSettings>,
        port: u16,
    ) -> Option<Self> {
        match Self::start(state, peers, settings.clone(), port, REAPPLY_EVERY) {
            Ok(service) => Some(service),
            Err(e) => {
                log::warn!("site filter: the proxy could not start on port {port}: {e}");
                log_lines(settings.remove(port));
                None
            }
        }
    }

    pub fn port(&self) -> u16 {
        self.port
    }

    /// Stops the settings thread, takes the settings away and stops the proxy.
    pub fn stop(&mut self) {
        let Some(tx) = self.stop_tx.take() else {
            return;
        };
        let _ = tx.send(());
        if let Some(t) = self.thread.take() {
            let _ = t.join();
        }
        log_lines(self.settings.remove(self.port));
        self.proxy.stop();
    }
}

impl Drop for FilterService {
    fn drop(&mut self) {
        self.stop();
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::filter::NoPeers;
    use std::sync::Mutex;

    #[derive(Default)]
    struct Recorder(Mutex<Vec<String>>);

    impl Recorder {
        fn calls(&self) -> Vec<String> {
            self.0.lock().unwrap().clone()
        }
    }

    impl BrowserSettings for Recorder {
        fn apply(&self, port: u16) -> Vec<String> {
            self.0.lock().unwrap().push(format!("apply {port}"));
            Vec::new()
        }
        fn remove(&self, port: u16) -> Vec<String> {
            self.0.lock().unwrap().push(format!("remove {port}"));
            Vec::new()
        }
    }

    fn start(rec: &Arc<Recorder>, every: Duration) -> FilterService {
        FilterService::start(FilterState::new(), Arc::new(NoPeers), rec.clone(), 0, every).unwrap()
    }

    #[test]
    fn the_settings_are_written_for_the_port_that_is_listening_and_removed_on_stop() {
        let rec = Arc::new(Recorder::default());
        let mut s = start(&rec, Duration::from_secs(3600));
        let port = s.port();
        assert_ne!(port, 0);
        // The settings thread writes at once.
        for _ in 0..100 {
            if !rec.calls().is_empty() {
                break;
            }
            std::thread::sleep(Duration::from_millis(20));
        }
        assert_eq!(rec.calls(), vec![format!("apply {port}")]);

        s.stop();
        assert_eq!(
            rec.calls(),
            vec![format!("apply {port}"), format!("remove {port}")]
        );
        s.stop();
        assert_eq!(rec.calls().len(), 2, "stopping twice removes once");
    }

    #[test]
    fn the_settings_are_written_again_and_again() {
        let rec = Arc::new(Recorder::default());
        let mut s = start(&rec, Duration::from_millis(20));
        for _ in 0..200 {
            if rec
                .calls()
                .iter()
                .filter(|c| c.starts_with("apply"))
                .count()
                >= 3
            {
                break;
            }
            std::thread::sleep(Duration::from_millis(20));
        }
        s.stop();
        assert!(
            rec.calls()
                .iter()
                .filter(|c| c.starts_with("apply"))
                .count()
                >= 3
        );
    }

    #[test]
    fn a_port_that_is_taken_leaves_no_settings_behind() {
        let taken = std::net::TcpListener::bind("127.0.0.1:0").unwrap();
        let port = taken.local_addr().unwrap().port();
        let rec = Arc::new(Recorder::default());

        let s =
            FilterService::start_or_clean(FilterState::new(), Arc::new(NoPeers), rec.clone(), port);

        assert!(s.is_none());
        assert_eq!(
            rec.calls(),
            vec![format!("remove {port}")],
            "no apply, and the old ones go"
        );
    }
}
