//! The site filter: a small web proxy on this PC that the browsers are told to use. It sees the
//! host of every connection before any page is fetched, so a blocked site never loads. The
//! rules are those of the account that owns the connecting program, found through the Windows
//! session of the connection; connections of accounts without rules (the parent) and of unknown
//! programs pass through untouched.
//!
//! - [`FilterState`]: what the runner tells the proxy (rules per account, sessions per account).
//! - [`proxy`]: the proxy itself (plain `std::net`, one thread per connection).
//! - [`policy`]: the browser settings that point the browsers at the proxy and lock them.

pub mod policy;
pub mod proxy;
pub mod service;

use std::collections::{BTreeMap, BTreeSet};
use std::net::SocketAddr;
use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::{Arc, Mutex, MutexGuard};

use wyt_core::access::{Access, Verdict};

/// The port of the proxy on 127.0.0.1. The browser settings name it, so it is fixed.
pub const DEFAULT_PORT: u16 = 17180;

/// What the proxy does with one request.
#[derive(Debug, Clone, PartialEq, Eq)]
pub enum Decision {
    Pass,
    /// Refuse it; `sid` is the account whose rules said so.
    Block {
        sid: String,
    },
}

/// Finds out which Windows session a connection to the proxy comes from.
pub trait PeerResolver: Send + Sync {
    /// `peer` is the address of the client end of the connection, `proxy_port` the port it
    /// connected to. `None` when unknown (then the request passes).
    fn session_of(&self, peer: SocketAddr, proxy_port: u16) -> Option<u32>;
}

/// A resolver that knows nothing: everything passes.
#[derive(Debug, Clone, Copy, Default)]
pub struct NoPeers;

impl PeerResolver for NoPeers {
    fn session_of(&self, _: SocketAddr, _: u16) -> Option<u32> {
        None
    }
}

/// The settings of the browsers that make them use the proxy (the registry and files of
/// [`policy`] on Windows).
pub trait BrowserSettings: Send + Sync {
    /// Makes the browsers use the proxy on `port`; one line for each thing done or failed.
    fn apply(&self, port: u16) -> Vec<String>;
    /// Takes those settings away again.
    fn remove(&self, port: u16) -> Vec<String>;
}

/// No browser settings (development and tests): the proxy runs but nothing points at it.
#[derive(Debug, Clone, Copy, Default)]
pub struct NoSettings;

impl BrowserSettings for NoSettings {
    fn apply(&self, _: u16) -> Vec<String> {
        Vec::new()
    }
    fn remove(&self, _: u16) -> Vec<String> {
        Vec::new()
    }
}

#[derive(Debug, Default)]
struct Inner {
    access: BTreeMap<String, Access>,
    sessions: BTreeMap<u32, String>,
    logged: BTreeSet<String>,
}

/// Shared between the runner (writes) and the proxy threads (read).
#[derive(Debug)]
pub struct FilterState {
    enabled: AtomicBool,
    inner: Mutex<Inner>,
}

impl FilterState {
    pub fn new() -> Arc<Self> {
        Arc::new(Self {
            enabled: AtomicBool::new(true),
            inner: Mutex::new(Inner::default()),
        })
    }

    fn lock(&self) -> MutexGuard<'_, Inner> {
        self.inner
            .lock()
            .unwrap_or_else(std::sync::PoisonError::into_inner)
    }

    /// Off: nothing is refused (debug mode: nothing may be closed or blocked).
    pub fn set_enabled(&self, enabled: bool) {
        self.enabled.store(enabled, Ordering::SeqCst);
    }

    pub fn set_access(&self, sid: &str, access: Access) {
        self.lock().access.insert(sid.to_owned(), access);
    }

    /// The sessions of the accounts that are logged on: `session -> sid`. Accounts that are no
    /// longer in it lose their rules here too.
    pub fn set_sessions(&self, sessions: BTreeMap<u32, String>) {
        let mut inner = self.lock();
        let alive: BTreeSet<&String> = sessions.values().collect();
        inner.access.retain(|sid, _| alive.contains(sid));
        inner.sessions = sessions;
    }

    /// The decision for a request of `session` for `host` (and `path`, where the proxy can see
    /// it: plain HTTP only).
    pub fn decide(&self, session: Option<u32>, host: &str, path: Option<&str>) -> Decision {
        if !self.enabled.load(Ordering::SeqCst) {
            return Decision::Pass;
        }
        let Some(session) = session else {
            return Decision::Pass;
        };
        let inner = self.lock();
        let Some(sid) = inner.sessions.get(&session) else {
            return Decision::Pass;
        };
        match inner.access.get(sid) {
            Some(access) if access.site_verdict(host, path) == Verdict::Blocked => {
                Decision::Block { sid: sid.clone() }
            }
            _ => Decision::Pass,
        }
    }

    /// True the first time `key` is asked for: lets the log say a thing once.
    pub fn first_time(&self, key: &str) -> bool {
        let mut inner = self.lock();
        inner.logged.len() < 500 && inner.logged.insert(key.to_owned())
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn access(block: &[&str]) -> Access {
        Access {
            block_sites: block.iter().map(|s| (*s).to_owned()).collect(),
            ..Access::default()
        }
    }

    fn state() -> Arc<FilterState> {
        let s = FilterState::new();
        s.set_sessions(BTreeMap::from([
            (3, "KID".to_owned()),
            (1, "DAD".to_owned()),
        ]));
        s.set_access("KID", access(&["tiktok.com", "youtube.com/shorts"]));
        s
    }

    #[test]
    fn the_rules_of_the_account_of_the_session_apply() {
        let s = state();
        assert_eq!(
            s.decide(Some(3), "www.tiktok.com", None),
            Decision::Block { sid: "KID".into() }
        );
        assert_eq!(s.decide(Some(3), "example.com", None), Decision::Pass);
    }

    #[test]
    fn another_account_unknown_sessions_and_unknown_peers_pass() {
        let s = state();
        assert_eq!(
            s.decide(Some(1), "tiktok.com", None),
            Decision::Pass,
            "the parent"
        );
        assert_eq!(
            s.decide(Some(9), "tiktok.com", None),
            Decision::Pass,
            "no such session"
        );
        assert_eq!(
            s.decide(None, "tiktok.com", None),
            Decision::Pass,
            "peer unknown"
        );
    }

    #[test]
    fn a_path_rule_needs_the_path_so_a_tunnel_is_not_refused_by_it() {
        let s = state();
        assert_eq!(s.decide(Some(3), "youtube.com", None), Decision::Pass);
        assert_eq!(
            s.decide(Some(3), "youtube.com", Some("/shorts/abc")),
            Decision::Block { sid: "KID".into() }
        );
    }

    #[test]
    fn switched_off_nothing_is_refused() {
        let s = state();
        s.set_enabled(false);
        assert_eq!(s.decide(Some(3), "tiktok.com", None), Decision::Pass);
        s.set_enabled(true);
        assert_ne!(s.decide(Some(3), "tiktok.com", None), Decision::Pass);
    }

    #[test]
    fn an_account_that_logs_off_loses_its_rules() {
        let s = state();
        s.set_sessions(BTreeMap::from([(1, "DAD".to_owned())]));
        assert_eq!(s.decide(Some(3), "tiktok.com", None), Decision::Pass);
        // Logging on again without new rules from the server does not bring the old ones back.
        s.set_sessions(BTreeMap::from([(3, "KID".to_owned())]));
        assert_eq!(s.decide(Some(3), "tiktok.com", None), Decision::Pass);
    }

    #[test]
    fn the_log_says_a_thing_once() {
        let s = state();
        assert!(s.first_time("a"));
        assert!(!s.first_time("a"));
        assert!(s.first_time("b"));
    }
}
