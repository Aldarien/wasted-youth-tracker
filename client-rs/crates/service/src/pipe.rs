//! The transport between the service and the session helpers (P3-8.1), behind traits so the hub
//! logic runs on any platform. The real implementation is `win_pipe` (named pipe, `cfg(windows)`).
//!
//! **Trust rule.** [`Connection::peer`] is the *only* source of the helper's session and Windows
//! account. An implementation must take them from the operating system (the pipe client's own
//! token), never from a message. The hub never reads those fields out of a [`HelperMessage`].

use std::collections::VecDeque;
use std::fmt;
use std::sync::{Arc, Mutex, MutexGuard};

use wyt_core::protocol::AccountRef;
use wyt_ipc::{HelperMessage, ServiceMessage, WindowInfo};

#[derive(Debug)]
pub struct PipeError(pub String);

impl fmt::Display for PipeError {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str(&self.0)
    }
}

impl std::error::Error for PipeError {}

/// Who is on the other end, as the operating system says.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct PeerIdentity {
    /// Terminal-services session of the client process.
    pub session: u32,
    /// Account of the client's token (SID and user name).
    pub account: AccountRef,
    /// Client process id (diagnostics only).
    pub pid: u32,
}

/// One accepted client. Any error means the connection is dead and must be dropped.
pub trait Connection: Send {
    fn send(&mut self, msg: &ServiceMessage) -> Result<(), PipeError>;
    /// Non-blocking: `Ok(None)` when nothing complete has arrived.
    fn try_recv(&mut self) -> Result<Option<HelperMessage>, PipeError>;
    /// Identity from the OS. May fail until the client has sent its first message (the Windows
    /// implementation impersonates the client, which requires a read first).
    fn peer(&mut self) -> Result<PeerIdentity, PipeError>;
}

pub trait PipeServer: Send {
    /// Non-blocking: a newly connected client, if any.
    fn try_accept(&mut self) -> Result<Option<Box<dyn Connection>>, PipeError>;
}

/// In-memory server for tests. [`FakePipeHandle::connect`] plays a helper starting up.
#[derive(Debug, Default)]
pub struct FakePipeServer {
    incoming: Arc<Mutex<VecDeque<Box<dyn Connection>>>>,
}

/// Cloneable handle to a [`FakePipeServer`].
#[derive(Debug, Clone, Default)]
pub struct FakePipeHandle {
    incoming: Arc<Mutex<VecDeque<Box<dyn Connection>>>>,
}

impl FakePipeServer {
    pub fn new() -> (Self, FakePipeHandle) {
        let incoming = Arc::new(Mutex::new(VecDeque::new()));
        (
            Self {
                incoming: Arc::clone(&incoming),
            },
            FakePipeHandle { incoming },
        )
    }
}

impl PipeServer for FakePipeServer {
    fn try_accept(&mut self) -> Result<Option<Box<dyn Connection>>, PipeError> {
        Ok(lock(&self.incoming).pop_front())
    }
}

#[derive(Debug, Default)]
struct Wire {
    to_service: VecDeque<HelperMessage>,
    to_helper: Vec<ServiceMessage>,
    /// The helper side hung up (or the service dropped the connection).
    closed: bool,
    /// Windows this fake helper reports whenever it is asked (`ListWindows`), if set.
    auto_windows: Option<Vec<WindowInfo>>,
    /// The fake helper hangs up as soon as it is asked for its windows (died mid-request).
    die_when_asked: bool,
}

fn lock<T>(m: &Mutex<T>) -> MutexGuard<'_, T> {
    m.lock().unwrap_or_else(std::sync::PoisonError::into_inner)
}

/// The helper's end of a fake connection.
#[derive(Debug, Clone)]
pub struct FakeClient {
    wire: Arc<Mutex<Wire>>,
}

impl FakeClient {
    pub fn send(&self, msg: HelperMessage) {
        lock(&self.wire).to_service.push_back(msg);
    }

    /// Everything the service sent so far.
    pub fn received(&self) -> Vec<ServiceMessage> {
        lock(&self.wire).to_helper.clone()
    }

    /// Play a helper that dies right after it received a `ListWindows`.
    pub fn die_when_asked_for_windows(&self) {
        lock(&self.wire).die_when_asked = true;
    }

    /// Play a helper that answers every `ListWindows` with these windows.
    pub fn auto_list_windows(&self, windows: Vec<WindowInfo>) {
        lock(&self.wire).auto_windows = Some(windows);
    }

    /// Like [`Self::received`], without the window-list requests the loop makes every round.
    pub fn received_dialogs(&self) -> Vec<ServiceMessage> {
        self.received()
            .into_iter()
            .filter(|m| !matches!(m, ServiceMessage::ListWindows { .. }))
            .collect()
    }

    pub fn hang_up(&self) {
        lock(&self.wire).closed = true;
    }

    /// True once the service dropped its end.
    pub fn is_closed(&self) -> bool {
        lock(&self.wire).closed
    }
}

struct FakeConnection {
    wire: Arc<Mutex<Wire>>,
    identity: PeerIdentity,
}

impl Drop for FakeConnection {
    fn drop(&mut self) {
        lock(&self.wire).closed = true;
    }
}

impl Connection for FakeConnection {
    fn send(&mut self, msg: &ServiceMessage) -> Result<(), PipeError> {
        let mut w = lock(&self.wire);
        if w.closed {
            return Err(PipeError("broken pipe".into()));
        }
        w.to_helper.push(msg.clone());
        if matches!(msg, ServiceMessage::ListWindows { .. }) && w.die_when_asked {
            w.closed = true;
            return Ok(());
        }
        if let (ServiceMessage::ListWindows { request }, Some(list)) = (msg, w.auto_windows.clone())
        {
            w.to_service.push_back(HelperMessage::Windows {
                request: *request,
                windows: list,
                foreground: None,
                truncated: false,
            });
        }
        Ok(())
    }

    fn try_recv(&mut self) -> Result<Option<HelperMessage>, PipeError> {
        let mut w = lock(&self.wire);
        if let Some(m) = w.to_service.pop_front() {
            return Ok(Some(m));
        }
        if w.closed {
            return Err(PipeError("broken pipe".into()));
        }
        Ok(None)
    }

    fn peer(&mut self) -> Result<PeerIdentity, PipeError> {
        Ok(self.identity.clone())
    }
}

impl FakePipeHandle {
    /// A client connects. `os_identity` is what the "operating system" reports about it; what the
    /// client then writes in its messages is independent of that.
    pub fn connect(&self, os_identity: PeerIdentity) -> FakeClient {
        let wire = Arc::new(Mutex::new(Wire::default()));
        lock(&self.incoming).push_back(Box::new(FakeConnection {
            wire: Arc::clone(&wire),
            identity: os_identity,
        }));
        FakeClient { wire }
    }
}

impl fmt::Debug for dyn Connection {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str("Connection")
    }
}

/// DACL of the helper pipe (SDDL): SYSTEM full control; interactive users (IU) read and write
/// (0x12019b = FILE_GENERIC_READ | FILE_GENERIC_WRITE) but not `FILE_CREATE_PIPE_INSTANCE` (0x4),
/// so a user process cannot create a look-alike instance. Nobody else.
pub const PIPE_SDDL: &str = "D:(A;;GA;;;SY)(A;;0x12019b;;;IU)";

/// What `ConnectNamedPipe` on a non-blocking server instance told us.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum ConnectState {
    /// A client is (or was) connected: hand the instance out and listen on a fresh one.
    Connected,
    /// Still waiting for a client.
    Listening,
    /// Anything else: this instance is unusable and must be replaced.
    Broken,
}

pub const ERROR_NO_DATA: u32 = 232;
pub const ERROR_PIPE_CONNECTED: u32 = 535;
pub const ERROR_PIPE_LISTENING: u32 = 536;

/// Classify a Win32 error code of `ConnectNamedPipe` (`None` = success).
///
/// `ERROR_NO_DATA` means the client connected **and already closed** before the next poll. It must
/// count as connected: the instance then yields whatever the client sent, or a broken-pipe error,
/// and is dropped (disconnected and closed) by the hub. Treating it as fatal left the one
/// listening instance dead forever, so every later client got `ERROR_PIPE_BUSY` (231).
pub fn classify_connect(error: Option<u32>) -> ConnectState {
    match error {
        None | Some(ERROR_PIPE_CONNECTED) | Some(ERROR_NO_DATA) => ConnectState::Connected,
        Some(ERROR_PIPE_LISTENING) => ConnectState::Listening,
        Some(_) => ConnectState::Broken,
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_client_that_came_and_went_still_counts_as_connected() {
        assert_eq!(classify_connect(None), ConnectState::Connected);
        assert_eq!(
            classify_connect(Some(ERROR_PIPE_CONNECTED)),
            ConnectState::Connected
        );
        assert_eq!(
            classify_connect(Some(ERROR_NO_DATA)),
            ConnectState::Connected
        );
        assert_eq!(
            classify_connect(Some(ERROR_PIPE_LISTENING)),
            ConnectState::Listening
        );
        assert_eq!(classify_connect(Some(5)), ConnectState::Broken);
    }

    #[test]
    fn the_dacl_gives_users_no_right_to_create_pipe_instances() {
        assert!(PIPE_SDDL.contains("(A;;GA;;;SY)"));
        let iu = PIPE_SDDL
            .split('(')
            .find(|a| a.ends_with(";IU)"))
            .expect("an IU entry");
        let mask = u32::from_str_radix(iu.split(';').nth(2).unwrap().trim_start_matches("0x"), 16)
            .unwrap();
        assert_eq!(
            mask & 0x4,
            0,
            "FILE_CREATE_PIPE_INSTANCE must not be granted"
        );
        for who in ["WD", "AN", "NU", "BU", "AU"] {
            assert!(!PIPE_SDDL.contains(&format!(";;;{who})")), "{who}");
        }
        assert_eq!(PIPE_SDDL.matches("(A;").count(), 2);
    }
}
