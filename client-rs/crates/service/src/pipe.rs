//! The transport between the service and the session helpers (P3-8.1), behind traits so the hub
//! logic runs on any platform. The real implementation is `win_pipe` (named pipe, `cfg(windows)`).
//!
//! **Trust rule.** [`Connection::peer`] is the *only* source of the helper's session and Windows
//! account. An implementation must take them from the operating system (the pipe client's own
//! token), never from a message. The hub never reads those fields out of a [`HelperMessage`].

use std::collections::VecDeque;
use std::fmt;
use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::{Arc, Mutex, MutexGuard};
use std::thread::JoinHandle;
use std::time::Duration;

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

/// One server-side pipe instance that is waiting for a client.
pub trait ListenInstance: Send {
    /// Non-blocking: `Ok(true)` once a client is connected to this instance, `Ok(false)` while it
    /// still waits. An error means the instance is unusable and must be replaced.
    fn poll_connect(&mut self) -> Result<bool, PipeError>;
    /// The connected instance as a connection (only after `poll_connect` said `Ok(true)`).
    fn into_connection(self: Box<Self>) -> Box<dyn Connection>;
}

/// Creates the instances of one pipe. `first` marks the very first one (the real pipe makes
/// creation fail there if another process already owns the name).
pub trait InstanceFactory: Send {
    fn create(&mut self, first: bool) -> Result<Box<dyn ListenInstance>, PipeError>;
}

/// Most connected clients that may wait for the main loop to pick them up; a flood of silent
/// clients is dropped instead of piling up.
pub const MAX_WAITING_CLIENTS: usize = 16;

/// A [`PipeServer`] that accepts on a thread of its own, so a free listening instance exists
/// whatever the main loop is doing (a slow HTTP request, a window enumeration, a sleep). The next
/// instance is created *before* the connected one is handed on; `try_accept` only collects what the
/// thread has accepted. Dropping it stops and joins the thread within one `tick`.
#[derive(Debug)]
pub struct AcceptThread {
    accepted: Arc<Mutex<VecDeque<Box<dyn Connection>>>>,
    stop: Arc<AtomicBool>,
    thread: Option<JoinHandle<()>>,
}

impl AcceptThread {
    /// `first` is the already-created first instance; `tick` is how often a waiting instance is
    /// polled (and the longest the thread takes to notice the stop request).
    pub fn start(
        mut factory: Box<dyn InstanceFactory>,
        first: Box<dyn ListenInstance>,
        tick: Duration,
    ) -> Self {
        let accepted = Arc::new(Mutex::new(VecDeque::new()));
        let stop = Arc::new(AtomicBool::new(false));
        let (queue, flag) = (Arc::clone(&accepted), Arc::clone(&stop));
        let thread = std::thread::spawn(move || {
            let mut listening: Option<Box<dyn ListenInstance>> = Some(first);
            let mut create_failing = false;
            while !flag.load(Ordering::Relaxed) {
                let Some(instance) = listening.as_mut() else {
                    match factory.create(false) {
                        Ok(i) => {
                            create_failing = false;
                            listening = Some(i);
                        }
                        Err(e) => {
                            if !create_failing {
                                log::warn!("helper pipe: cannot create a listening instance: {e}");
                            }
                            create_failing = true;
                            std::thread::sleep(tick);
                        }
                    }
                    continue;
                };
                match instance.poll_connect() {
                    Ok(false) => std::thread::sleep(tick),
                    Ok(true) => {
                        let connected = listening.take().expect("just polled");
                        // First make sure somebody is listening again, then hand the client on.
                        match factory.create(false) {
                            Ok(next) => listening = Some(next),
                            Err(e) => log::warn!("helper pipe: no new listening instance yet: {e}"),
                        }
                        let conn = connected.into_connection();
                        let mut q = lock(&queue);
                        if q.len() >= MAX_WAITING_CLIENTS {
                            log::warn!("helper pipe: too many waiting clients, dropped one");
                        } else {
                            log::info!(
                                "helper pipe: a client connected, a new listening instance follows"
                            );
                            q.push_back(conn);
                        }
                    }
                    Err(e) => {
                        log::warn!("pipe accept failed: {e}");
                        listening = None; // dropped: disconnected and closed, replaced next round
                        std::thread::sleep(tick);
                    }
                }
            }
        });
        Self {
            accepted,
            stop,
            thread: Some(thread),
        }
    }
}

impl PipeServer for AcceptThread {
    fn try_accept(&mut self) -> Result<Option<Box<dyn Connection>>, PipeError> {
        Ok(lock(&self.accepted).pop_front())
    }
}

impl Drop for AcceptThread {
    fn drop(&mut self) {
        self.stop.store(true, Ordering::Relaxed);
        if let Some(t) = self.thread.take() {
            let _ = t.join();
        }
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

    // ---- the accept thread (HI-23): a free instance whatever the main loop does ----

    use std::time::Instant;

    #[derive(Default)]
    struct Net {
        /// Clients that are trying to connect and found no connected instance yet.
        clients: usize,
        /// Instances that are waiting for a client right now.
        listening: usize,
        accepted: usize,
        creates_to_fail: usize,
        break_next_poll: bool,
    }

    type SharedNet = Arc<Mutex<Net>>;

    struct FakeInstance(SharedNet);
    struct FakeFactory(SharedNet);
    struct FakeConn;

    impl Connection for FakeConn {
        fn send(&mut self, _: &ServiceMessage) -> Result<(), PipeError> {
            Ok(())
        }
        fn try_recv(&mut self) -> Result<Option<HelperMessage>, PipeError> {
            Ok(None)
        }
        fn peer(&mut self) -> Result<PeerIdentity, PipeError> {
            Err(PipeError("fake".into()))
        }
    }

    impl ListenInstance for FakeInstance {
        fn poll_connect(&mut self) -> Result<bool, PipeError> {
            let mut n = lock(&self.0);
            if n.break_next_poll {
                n.break_next_poll = false;
                return Err(PipeError("broken".into()));
            }
            if n.clients > 0 {
                n.clients -= 1;
                n.accepted += 1;
                return Ok(true);
            }
            Ok(false)
        }
        fn into_connection(self: Box<Self>) -> Box<dyn Connection> {
            Box::new(FakeConn)
        }
    }

    impl Drop for FakeInstance {
        fn drop(&mut self) {
            let mut n = lock(&self.0);
            n.listening = n.listening.saturating_sub(1);
        }
    }

    impl InstanceFactory for FakeFactory {
        fn create(&mut self, _first: bool) -> Result<Box<dyn ListenInstance>, PipeError> {
            let mut n = lock(&self.0);
            if n.creates_to_fail > 0 {
                n.creates_to_fail -= 1;
                return Err(PipeError("no instance".into()));
            }
            n.listening += 1;
            Ok(Box::new(FakeInstance(Arc::clone(&self.0))))
        }
    }

    fn start(net: &SharedNet) -> AcceptThread {
        let mut factory = FakeFactory(Arc::clone(net));
        let first = factory.create(true).unwrap();
        AcceptThread::start(Box::new(factory), first, Duration::from_millis(2))
    }

    fn wait_for(what: &str, mut ok: impl FnMut() -> bool) {
        let end = Instant::now() + Duration::from_secs(5);
        while !ok() {
            assert!(Instant::now() < end, "timed out waiting for: {what}");
            std::thread::sleep(Duration::from_millis(2));
        }
    }

    #[test]
    fn clients_are_accepted_while_the_main_loop_never_polls() {
        let net = SharedNet::default();
        let mut server = start(&net);
        // Five helpers connect one after the other; nobody calls try_accept in between (the main
        // loop is busy with an HTTP request).
        for n in 1..=5 {
            lock(&net).clients += 1;
            wait_for("the client to be accepted", || lock(&net).accepted == n);
            wait_for("a new listening instance", || lock(&net).listening == 1);
        }
        let mut got = 0;
        while server.try_accept().unwrap().is_some() {
            got += 1;
        }
        assert_eq!(got, 5);
    }

    #[test]
    fn simultaneous_clients_each_get_an_instance() {
        let net = SharedNet::default();
        let _server = start(&net);
        lock(&net).clients += 3;
        wait_for("three accepts", || lock(&net).accepted == 3);
        wait_for("a listening instance", || lock(&net).listening == 1);
    }

    #[test]
    fn a_failing_create_is_retried_until_it_works() {
        let net = SharedNet::default();
        let _server = start(&net);
        lock(&net).creates_to_fail = 3;
        lock(&net).clients += 1; // accepted; the next instance fails to be created three times
        wait_for("a listening instance again", || lock(&net).listening == 1);
        lock(&net).clients += 1;
        wait_for("the second client", || lock(&net).accepted == 2);
    }

    #[test]
    fn a_broken_instance_is_replaced_not_kept_as_the_listener() {
        let net = SharedNet::default();
        let _server = start(&net);
        lock(&net).break_next_poll = true;
        wait_for("a replacement", || {
            let n = lock(&net);
            !n.break_next_poll && n.listening == 1
        });
        lock(&net).clients += 1;
        wait_for("the client after the break", || lock(&net).accepted == 1);
    }

    #[test]
    fn a_flood_of_clients_that_nobody_collects_is_bounded() {
        let net = SharedNet::default();
        let mut server = start(&net);
        lock(&net).clients += MAX_WAITING_CLIENTS + 10;
        wait_for("all accepted", || {
            lock(&net).accepted == MAX_WAITING_CLIENTS + 10
        });
        let mut kept = 0;
        while server.try_accept().unwrap().is_some() {
            kept += 1;
        }
        assert_eq!(kept, MAX_WAITING_CLIENTS);
    }

    #[test]
    fn dropping_the_server_stops_the_thread_at_once() {
        let net = SharedNet::default();
        let server = start(&net);
        let t0 = Instant::now();
        drop(server);
        assert!(t0.elapsed() < Duration::from_secs(1), "{:?}", t0.elapsed());
        assert_eq!(lock(&net).listening, 0, "the instance was not closed");
    }
}
