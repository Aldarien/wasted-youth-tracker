//! Messages exchanged between the service (SYSTEM, session 0) and the per-session helper over a
//! named pipe, and the codec that frames them.
//!
//! The pipe carries no authority about *who* the helper is: the service learns the account and
//! session from the pipe client's own token (see `wyt-service`), so the `account` a helper puts in
//! its [`HelperMessage::Hello`] is a claim for diagnostics only.

pub mod codec;
pub mod message;

pub use codec::{
    decode_frame, encode, read_message, write_message, CodecError, FrameBuffer, MAX_FRAME_LEN,
    PROTOCOL_VERSION,
};
pub use message::{AccountClaim, HelperMessage, LimitRow, ServiceMessage, StatusRow, WindowInfo};

/// Name of the named pipe the service listens on and the helpers connect to.
pub const PIPE_NAME: &str = r"\\.\pipe\wyt-helper-v1";
