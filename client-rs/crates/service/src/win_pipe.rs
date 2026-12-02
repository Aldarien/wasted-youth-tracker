//! The real named pipe (Windows only; needs a real PC to verify, see `MANUAL-CHECKS.md` HI-*).
//!
//! * One listening instance is always waiting, whatever the main loop is doing: a thread of its
//!   own (`pipe::AcceptThread`) accepts, creates the next instance first and queues the client.
//! * DACL (SDDL below): SYSTEM full control, interactive users read/write data but **not**
//!   `FILE_CREATE_PIPE_INSTANCE`, so a user process cannot create a look-alike instance of our
//!   pipe. Nobody else (no `Network`, no `Everyone`, no anonymous) gets access.
//! * `PIPE_REJECT_REMOTE_CLIENTS`: no connection from another machine, whatever the DACL says.
//! * `FILE_FLAG_FIRST_PIPE_INSTANCE` on the first instance: creation fails if some other process
//!   already owns the name (pipe squatting).
//! * Instances are non-blocking (`PIPE_NOWAIT`) so the main loop can poll them; reads use
//!   `PeekNamedPipe` first. The peer's identity comes from its token
//!   (`wyt_platform::win_token::Token::of_pipe_client`), never from a message.

use windows::core::PCWSTR;
use windows::Win32::Foundation::{LocalFree, HANDLE, HLOCAL, INVALID_HANDLE_VALUE};
use windows::Win32::Security::Authorization::{
    ConvertSecurityDescriptorToStringSecurityDescriptorW,
    ConvertStringSecurityDescriptorToSecurityDescriptorW, GetSecurityInfo, SDDL_REVISION_1,
    SE_KERNEL_OBJECT,
};
use windows::Win32::Security::{
    DACL_SECURITY_INFORMATION, PSECURITY_DESCRIPTOR, SECURITY_ATTRIBUTES,
};
use windows::Win32::Storage::FileSystem::{
    ReadFile, WriteFile, FILE_FLAG_FIRST_PIPE_INSTANCE, PIPE_ACCESS_DUPLEX,
};
use windows::Win32::System::Pipes::{
    ConnectNamedPipe, CreateNamedPipeW, DisconnectNamedPipe, GetNamedPipeClientProcessId,
    PeekNamedPipe, PIPE_NOWAIT, PIPE_READMODE_BYTE, PIPE_REJECT_REMOTE_CLIENTS, PIPE_TYPE_BYTE,
    PIPE_UNLIMITED_INSTANCES,
};
use wyt_core::protocol::AccountRef;
use wyt_ipc::{encode, FrameBuffer, HelperMessage, ServiceMessage, MAX_FRAME_LEN};
use wyt_platform::win_token::Token;

use std::time::Duration;

use crate::pipe::{
    classify_connect, AcceptThread, ConnectState, Connection, InstanceFactory, ListenInstance,
    PeerIdentity, PipeError, PipeServer, PIPE_SDDL,
};

const BUFFER: u32 = (MAX_FRAME_LEN + 4) as u32;

/// An owned pipe handle.
#[derive(Debug)]
struct PipeHandle(HANDLE);

// SAFETY: a pipe handle is just a kernel object reference; it is used from one thread at a time
// (the hub serialises access behind a mutex).
unsafe impl Send for PipeHandle {}

impl Drop for PipeHandle {
    fn drop(&mut self) {
        // SAFETY: the handle is owned by this value and closed exactly once; disconnecting first
        // makes the client see a closed pipe at once.
        unsafe {
            let _ = DisconnectNamedPipe(self.0);
            let _ = windows::Win32::Foundation::CloseHandle(self.0);
        }
    }
}

fn err(what: &str, e: impl std::fmt::Display) -> PipeError {
    PipeError(format!("{what}: {e}"))
}

fn create_instance(name: &[u16], first: bool) -> Result<PipeHandle, PipeError> {
    let sddl: Vec<u16> = PIPE_SDDL.encode_utf16().chain(Some(0)).collect();
    let mut sd = PSECURITY_DESCRIPTOR::default();
    // SAFETY: SDDL is a valid NUL-terminated string; `sd` receives a LocalAlloc block freed below.
    unsafe {
        ConvertStringSecurityDescriptorToSecurityDescriptorW(
            PCWSTR(sddl.as_ptr()),
            SDDL_REVISION_1,
            &mut sd,
            None,
        )
    }
    .map_err(|e| err("security descriptor", e))?;
    let attrs = SECURITY_ATTRIBUTES {
        nLength: std::mem::size_of::<SECURITY_ATTRIBUTES>() as u32,
        lpSecurityDescriptor: sd.0,
        bInheritHandle: false.into(),
    };
    let mut open = PIPE_ACCESS_DUPLEX;
    if first {
        open |= FILE_FLAG_FIRST_PIPE_INSTANCE;
    }
    // SAFETY: `name` is NUL-terminated UTF-16; `attrs` and the descriptor behind it live until
    // after the call.
    let handle = unsafe {
        CreateNamedPipeW(
            PCWSTR(name.as_ptr()),
            open,
            PIPE_TYPE_BYTE | PIPE_READMODE_BYTE | PIPE_NOWAIT | PIPE_REJECT_REMOTE_CLIENTS,
            PIPE_UNLIMITED_INSTANCES,
            BUFFER,
            BUFFER,
            0,
            Some(&attrs),
        )
    };
    // SAFETY: `sd` was allocated by the conversion call above and is no longer needed (the
    // kernel copied it into the pipe).
    unsafe {
        let _ = LocalFree(HLOCAL(sd.0));
    }
    if handle == INVALID_HANDLE_VALUE {
        return Err(err("CreateNamedPipeW", windows::core::Error::from_win32()));
    }
    Ok(PipeHandle(handle))
}

/// How often the accept thread looks at its waiting instance (and the longest it needs to notice
/// that the service is stopping).
const ACCEPT_TICK: Duration = Duration::from_millis(10);

/// A server instance that waits for a client.
struct WinListening(PipeHandle);

impl ListenInstance for WinListening {
    fn poll_connect(&mut self) -> Result<bool, PipeError> {
        // SAFETY: valid server pipe handle; no OVERLAPPED because the instance is non-blocking.
        let result = unsafe { ConnectNamedPipe(self.0 .0, None) };
        let code = result.as_ref().err().map(|e| {
            // HRESULT_FROM_WIN32 -> the plain Win32 code
            (e.code().0 as u32) & 0xFFFF
        });
        match classify_connect(code) {
            ConnectState::Connected => Ok(true),
            ConnectState::Listening => Ok(false),
            ConnectState::Broken => Err(err(
                "ConnectNamedPipe",
                result.expect_err("broken implies an error"),
            )),
        }
    }

    fn into_connection(self: Box<Self>) -> Box<dyn Connection> {
        Box::new(WinConnection {
            handle: self.0,
            buffer: FrameBuffer::new(),
            peer: None,
        })
    }
}

struct WinFactory {
    name: Vec<u16>,
}

impl InstanceFactory for WinFactory {
    fn create(&mut self, first: bool) -> Result<Box<dyn ListenInstance>, PipeError> {
        Ok(Box::new(WinListening(create_instance(&self.name, first)?)))
    }
}

/// The listening side: a thread keeps one instance waiting at all times (see
/// [`AcceptThread`]); the main loop only collects the clients it has accepted.
#[derive(Debug)]
pub struct WinPipeServer(AcceptThread);

impl WinPipeServer {
    /// Create the first instance. Fails if the name is already taken by another process.
    pub fn create(pipe_name: &str) -> Result<Self, PipeError> {
        let name: Vec<u16> = pipe_name.encode_utf16().chain(Some(0)).collect();
        let first = create_instance(&name, true)?;
        log_dacl(&first);
        Ok(Self(AcceptThread::start(
            Box::new(WinFactory { name }),
            Box::new(WinListening(first)),
            ACCEPT_TICK,
        )))
    }
}

impl PipeServer for WinPipeServer {
    fn try_accept(&mut self) -> Result<Option<Box<dyn Connection>>, PipeError> {
        self.0.try_accept()
    }
}

struct WinConnection {
    handle: PipeHandle,
    buffer: FrameBuffer,
    peer: Option<PeerIdentity>,
}

impl WinConnection {
    /// Bytes waiting in the pipe.
    fn available(&self) -> Result<u32, PipeError> {
        let mut avail = 0u32;
        // SAFETY: valid pipe handle; only the "bytes available" out-parameter is requested.
        unsafe { PeekNamedPipe(self.handle.0, None, 0, None, Some(&mut avail), None) }
            .map_err(|e| err("PeekNamedPipe", e))?;
        Ok(avail)
    }
}

impl Connection for WinConnection {
    fn send(&mut self, msg: &ServiceMessage) -> Result<(), PipeError> {
        let frame = encode(msg).map_err(|e| err("encode", e))?;
        let mut written = 0u32;
        // SAFETY: valid pipe handle; `frame` is readable for its whole length.
        unsafe { WriteFile(self.handle.0, Some(&frame), Some(&mut written), None) }
            .map_err(|e| err("WriteFile", e))?;
        if written as usize == frame.len() {
            Ok(())
        } else {
            // A non-blocking pipe took only part of it: the helper is not reading. Treat as dead.
            Err(PipeError("pipe full".into()))
        }
    }

    fn try_recv(&mut self) -> Result<Option<HelperMessage>, PipeError> {
        loop {
            // A complete frame may already be buffered (several messages in one read).
            if let Some(m) = self
                .buffer
                .next_message::<HelperMessage>()
                .map_err(|e| err("decode", e))?
            {
                return Ok(Some(m));
            }
            // An oversized or garbage header errors above; a flood of valid-looking partial data
            // is bounded because the decoder rejects any length over MAX_FRAME_LEN.
            let avail = self.available()?;
            if avail == 0 {
                return Ok(None);
            }
            let mut chunk = [0u8; 4096];
            let want = (avail as usize).min(chunk.len());
            let mut read = 0u32;
            // SAFETY: valid pipe handle; `chunk[..want]` is writable.
            unsafe {
                ReadFile(
                    self.handle.0,
                    Some(&mut chunk[..want]),
                    Some(&mut read),
                    None,
                )
            }
            .map_err(|e| err("ReadFile", e))?;
            self.buffer.push(&chunk[..read as usize]);
        }
    }

    fn peer(&mut self) -> Result<PeerIdentity, PipeError> {
        if let Some(p) = &self.peer {
            return Ok(p.clone());
        }
        // The token of the pipe client, as Windows recorded it when the client connected.
        let token = Token::of_pipe_client(self.handle.0)
            .ok_or_else(|| PipeError("cannot read the client token".into()))?;
        let session = token
            .session_id()
            .ok_or_else(|| PipeError("client token has no session".into()))?;
        let account = token
            .account()
            .ok_or_else(|| PipeError("client token has no user".into()))?;
        let mut pid = 0u32;
        // SAFETY: valid server pipe handle; `pid` is a valid out-pointer.
        unsafe { GetNamedPipeClientProcessId(self.handle.0, &mut pid) }
            .map_err(|e| err("GetNamedPipeClientProcessId", e))?;
        let identity = PeerIdentity {
            session,
            account: AccountRef {
                sid: account.sid,
                name: account.name,
            },
            pid,
        };
        self.peer = Some(identity.clone());
        Ok(identity)
    }
}

/// Log the DACL the kernel really holds for the pipe, read from our own server handle (no client
/// connection, so it cannot be confused by busy instances). The Windows checks read it from the
/// log (HI-1): `helper pipe DACL: D:(A;;FA;;;SY)(A;;0x12019b;;;IU)`.
fn log_dacl(pipe: &PipeHandle) {
    let mut sd = PSECURITY_DESCRIPTOR::default();
    // SAFETY: `pipe.0` is a valid handle owned by `pipe`; only the DACL is requested and `sd`
    // receives a LocalAlloc block that is freed below.
    let status = unsafe {
        GetSecurityInfo(
            pipe.0,
            SE_KERNEL_OBJECT,
            DACL_SECURITY_INFORMATION,
            None,
            None,
            None,
            None,
            Some(&mut sd),
        )
    };
    if status.is_err() {
        log::warn!("helper pipe DACL: GetSecurityInfo failed: {}", status.0);
        return;
    }
    let mut text = windows::core::PWSTR::null();
    // SAFETY: `sd` was filled by GetSecurityInfo; `text` receives a LocalAlloc string.
    let converted = unsafe {
        ConvertSecurityDescriptorToStringSecurityDescriptorW(
            sd,
            SDDL_REVISION_1,
            DACL_SECURITY_INFORMATION,
            &mut text,
            None,
        )
    };
    match converted {
        Ok(()) => {
            // SAFETY: a NUL-terminated UTF-16 string returned by the call above.
            let s = unsafe { text.to_string() }.unwrap_or_default();
            log::info!("helper pipe DACL: {s}");
            // SAFETY: allocated by the conversion call, freed once.
            unsafe {
                let _ = LocalFree(HLOCAL(text.0.cast()));
            }
        }
        Err(e) => log::warn!("helper pipe DACL: cannot convert: {e}"),
    }
    // SAFETY: allocated by GetSecurityInfo, freed once.
    unsafe {
        let _ = LocalFree(HLOCAL(sd.0));
    }
}
