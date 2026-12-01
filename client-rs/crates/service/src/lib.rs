//! The client service as a library: everything with logic lives here behind traits so it is
//! tested on any platform with fakes. The Windows glue (DPAPI, service control, WTS) is
//! `cfg(windows)` and kept thin.

pub mod keys;
pub mod store;
#[cfg(windows)]
pub mod win_store;
