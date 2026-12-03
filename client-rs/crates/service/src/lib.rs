//! The client service as a library: everything with logic lives here behind traits so it is
//! tested on any platform with fakes. The Windows glue (DPAPI, service control, WTS) is
//! `cfg(windows)` and kept thin.

pub mod api;
pub mod app;
pub mod config;
pub mod enroll;
pub mod filter;
pub mod http;
pub mod hub;
pub mod keys;
pub mod logging;
pub mod paths;
pub mod pipe;
pub mod queue;
pub mod runner;
pub mod sessions;
pub mod skew;
pub mod store;
pub mod transport;
pub mod uninstall;
pub mod update;
#[cfg(windows)]
pub mod win_account;
#[cfg(windows)]
pub mod win_desktop;
#[cfg(windows)]
pub mod win_filter;
#[cfg(windows)]
pub mod win_pipe;
#[cfg(windows)]
pub mod win_service;
#[cfg(windows)]
pub mod win_sessions;
#[cfg(windows)]
pub mod win_store;
