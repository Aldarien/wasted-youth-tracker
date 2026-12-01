//! The client service as a library: everything with logic lives here behind traits so it is
//! tested on any platform with fakes. The Windows glue (DPAPI, service control, WTS) is
//! `cfg(windows)` and kept thin.

pub mod api;
pub mod config;
pub mod enroll;
pub mod http;
pub mod keys;
pub mod paths;
pub mod runner;
pub mod skew;
pub mod store;
pub mod transport;
#[cfg(windows)]
pub mod win_store;
